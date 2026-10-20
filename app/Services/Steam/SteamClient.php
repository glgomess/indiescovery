<?php

namespace App\Services\Steam;

use App\Services\Library\SteamLibrary;
use App\Services\UpstreamUnavailable;
use Illuminate\Container\Attributes\Config;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reads a Steam user's public profile and owned games from the Steam Web API. */
class SteamClient
{
    /** Receives the Steam Web API base URL and key from config, injected by the container. */
    public function __construct(
        #[Config('services.steam.api_url')] private readonly string $apiUrl,
        #[Config('services.steam.key')] private readonly ?string $apiKey,
    ) {}

    /** A request pre-configured with the API key, a timeout and a short retry, since Steam is flaky. */
    private function request(): PendingRequest
    {
        return Http::baseUrl($this->apiUrl)
            ->timeout(10)
            ->retry(2, 200, throw: false)
            ->withQueryParameters(['key' => $this->apiKey]);
    }

    /**
     * Returns the user's owned games, flagged private when Steam hides them.
     *
     * Three outcomes that must never be confused: games, a private profile, and Steam not answering.
     * The first two come back in the SteamLibrary; the third throws, so a caller that persists a
     * library cannot overwrite it with an empty set -- see docs/internal_documentation.md.
     *
     * @throws UpstreamUnavailable
     */
    public function getOwnedGames(string $steamId): SteamLibrary
    {
        $response = $this->get('/IPlayerService/GetOwnedGames/v1/', [
            'steamid' => $steamId,
            'include_appinfo' => 'true',
            'include_played_free_games' => 'true',
        ]);

        // A private profile answers 200 with a bare `response` object; a genuinely empty public
        // library still carries game_count, so the absent key is the only signal Steam gives.
        if (! isset($response['response']['game_count'])) {
            return SteamLibrary::private();
        }

        return new SteamLibrary(array_map(SteamGame::fromApi(...), $response['response']['games'] ?? []));
    }

    /**
     * Returns the user's public profile, or null if it does not exist or Steam is unavailable.
     *
     * The summary is display-only, so an outage degrades to null here instead of propagating.
     */
    public function getPlayerSummary(string $steamId): ?SteamPlayer
    {
        try {
            $response = $this->get('/ISteamUser/GetPlayerSummaries/v2/', ['steamids' => $steamId]);
        } catch (UpstreamUnavailable) {
            return null;
        }

        $player = $response['response']['players'][0] ?? null;

        return $player === null ? null : SteamPlayer::fromApi($player);
    }

    /**
     * Returns one page of Steam's game list after $lastAppId, modified since $modifiedSince, or null if Steam
     * is unavailable. The page is the raw `response` object: apps, have_more_results, last_appid.
     */
    public function getAppList(?int $lastAppId, ?int $modifiedSince, int $maxResults): ?array
    {
        try {
            $response = $this->get('/IStoreService/GetAppList/v1/', array_filter([
                'include_games' => 'true',
                'max_results' => $maxResults,
                'last_appid' => $lastAppId,
                'if_modified_since' => $modifiedSince,
            ]));
        } catch (UpstreamUnavailable) {
            // The crawl reads null as "stop this run"; its cursor survives in crawl_state.
            return null;
        }

        return $response['response'] ?? null;
    }

    /**
     * Performs one Steam API call, throwing UpstreamUnavailable on any transport error or error status.
     *
     * Failing loudly is the safe default: only a 200 response can be read as "this is the real answer",
     * so no caller can mistake an outage, a timeout or a revoked key for empty data. Callers that are
     * happy to degrade catch it themselves.
     *
     * @throws UpstreamUnavailable
     */
    private function get(string $path, array $query): array
    {
        try {
            $response = $this->request()->get($path, $query);
        } catch (Throwable $e) {
            Log::warning('Steam API call failed', ['path' => $path, 'error' => $e->getMessage()]);

            throw new UpstreamUnavailable("Steam unreachable on $path: {$e->getMessage()}", previous: $e);
        }

        if ($response->failed()) {
            Log::warning('Steam API returned an error', ['path' => $path, 'status' => $response->status()]);

            throw new UpstreamUnavailable("Steam returned {$response->status()} on $path");
        }

        return $response->json() ?? [];
    }
}
