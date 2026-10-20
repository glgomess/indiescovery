<?php

namespace App\Services\Library;

use App\Models\User;
use App\Services\Steam\SteamClient;
use App\Services\UpstreamUnavailable;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Stores a Steam user's profile at login and refreshes their owned games snapshot when it is stale. */
class LibrarySync
{
    /** One insert's worth of rows; Postgres caps a statement at 65535 bound parameters. */
    private const CHUNK = 1000;

    /** Receives the Steam client and the sync windows from config. */
    public function __construct(
        private readonly SteamClient $steam,
        #[Config('library.resync_days')] private readonly int $resyncDays,
        #[Config('library.max_stale_days')] private readonly int $maxStaleDays,
        #[Config('library.min_retained')] private readonly float $minRetained,
    ) {}

    /**
     * Records the login and refreshes the library if it is stale; never throws, so Steam cannot block a login.
     *
     * The profile upsert is always inline because /api/me reads it immediately. The library fetch is
     * the slow part, so it runs after the response unless the user has no library yet or theirs is
     * past the hard ceiling. A failure anywhere leaves library_synced_at untouched, which is what
     * makes the next login retry: progress lives in the row, not in the job, exactly as the catalog
     * crawl works.
     */
    public function run(string $steamId): void
    {
        try {
            $user = $this->upsertUser($steamId);
        } catch (Throwable $e) {
            Log::error('Library sync could not record the login', ['steam_id' => $steamId, 'error' => $e->getMessage()]);

            return;
        }

        $freshness = LibraryFreshness::for($user->library_synced_at, $this->resyncDays, $this->maxStaleDays);

        if (! $freshness->needsSync()) {
            return;
        }

        if ($freshness->blocksResponse()) {
            $this->syncLibrary($user);

            return;
        }

        // Runs after the response is flushed, in this same process. Takes the user it closes over and
        // touches no request or session state, because both are already gone by the time it fires.
        defer(fn () => $this->syncLibrary($user));
    }

    /** Creates or refreshes the user row, keeping the old profile (or the steam id as a name) if Steam fails. */
    private function upsertUser(string $steamId): User
    {
        $user = User::find($steamId) ?? new User(['steam_id' => $steamId, 'persona_name' => $steamId]);
        $player = $this->steam->getPlayerSummary($steamId);

        if ($player !== null) {
            $user->fill([
                'persona_name' => $player->personaName,
                'avatar_url' => $player->avatarFull ?: null,
                'profile_url' => $player->profileUrl ?: null,
                'steam_created_at' => $player->timeCreated ? Carbon::createFromTimestamp($player->timeCreated) : null,
            ]);
        }

        $user->last_login_at = now();
        $user->save();

        return $user;
    }

    /** Fetches owned games and upserts them with the sync stamp in one transaction; failures keep the old snapshot. */
    private function syncLibrary(User $user): void
    {
        try {
            $library = $this->steam->getOwnedGames($user->steam_id);
        } catch (UpstreamUnavailable $e) {
            // Expected: Steam is down, rate limiting, or the key was revoked. Retried next login.
            Log::warning('Library sync skipped, Steam unavailable', ['steam_id' => $user->steam_id, 'error' => $e->getMessage()]);

            return;
        }

        if ($this->looksTruncated($user, $library)) {
            return;
        }

        $now = now();
        $rows = array_map(fn ($game) => [
            'steam_id' => $user->steam_id,
            'app_id' => $game->appId,
            'name' => $game->name,
            'playtime_minutes' => $game->playtimeForeverMinutes,
            'playtime_2w_minutes' => $game->playtimeTwoWeeksMinutes,
            'first_seen_at' => $now, // insert-only: excluded from the update columns below
            'last_seen_at' => $now,
        ], $library->games);

        try {
            DB::transaction(function () use ($user, $rows, $library, $now) {
                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    DB::table('owned_games')->upsert(
                        $chunk,
                        ['steam_id', 'app_id'],
                        ['name', 'playtime_minutes', 'playtime_2w_minutes', 'last_seen_at'],
                    );
                }

                // Stamped last, inside the same transaction: a fresh timestamp over a partial library
                // would strand the user for a whole resync window with nothing to retry it.
                $user->update(['library_synced_at' => $now, 'library_private' => $library->private]);
            });
        } catch (Throwable $e) {
            Log::error('Library sync failed to write', ['steam_id' => $user->steam_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * True when a 200 carried suspiciously fewer games than we already hold.
     *
     * Steam answers 200 with a partial list under load. Writing it would stamp library_synced_at
     * fresh over a bad snapshot, so the user keeps it for a whole window. A private profile is
     * exempt: no games is the correct answer there, and the old rows are kept regardless.
     */
    private function looksTruncated(User $user, SteamLibrary $library): bool
    {
        if ($library->private) {
            return false;
        }

        $stored = DB::table('owned_games')->where('steam_id', $user->steam_id)->count();

        if ($stored === 0 || $library->count() >= $stored * $this->minRetained) {
            return false;
        }

        Log::warning('Library sync rejected, response looks truncated', [
            'steam_id' => $user->steam_id,
            'stored' => $stored,
            'incoming' => $library->count(),
        ]);

        return true;
    }
}
