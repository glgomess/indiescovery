<?php

namespace App\Services\Steam;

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
    private function buildSteamApiRequest(): PendingRequest
    {
        return Http::baseUrl($this->apiUrl)
            ->timeout(10)
            ->retry(2, 200, throw: false)
            ->withQueryParameters(['key' => $this->apiKey]);
    }

    /**
     * Returns the games the user owns, or an empty list if the profile is private or Steam is unavailable.
     *
     * ponytail: an outage and a genuinely empty library are indistinguishable here. Harmless while
     * nothing is persisted, but once libraries are cached this MUST NOT overwrite stored data with
     * an empty list -- see docs/internal_documentation.md.
     */
    public function getOwnedGames(string $steamId): array
    {
        $body = $this->callSteamApi('/IPlayerService/GetOwnedGames/v1/', [
            'steamid' => $steamId,
            'include_appinfo' => 'true',
            'include_played_free_games' => 'true',
        ]);

        if ($body !== [] && ! isset($body['response']['games'])) {
            Log::info('Steam returned no games list, the profile is likely private', ['steam_id' => $steamId]);
        }

        return array_map(
            SteamGame::fromApi(...),
            $body['response']['games'] ?? []
        );
    }

    /** Returns the user's public profile, or null if it does not exist or Steam is unavailable. */
    public function getPlayerSummary(string $steamId): ?SteamPlayer
    {
        $body = $this->callSteamApi('/ISteamUser/GetPlayerSummaries/v2/', ['steamids' => $steamId]);
        $player = $body['response']['players'][0] ?? null;

        if ($player === null) {
            if ($body !== []) {
                Log::info('Steam has no profile for this steam id', ['steam_id' => $steamId]);
            }

            return null;
        }

        return SteamPlayer::fromApi($player);
    }

    /** Performs one Steam API call, turning any transport or upstream failure into an empty array. */
    private function callSteamApi(string $path, array $query): array
    {
        try {
            $response = $this->buildSteamApiRequest()->get($path, $query);
        } catch (Throwable $exception) {
            Log::warning('Steam API call failed', ['path' => $path, 'query' => $query, 'error' => $exception->getMessage()]);

            return [];
        }

        if ($response->failed()) {
            Log::warning('Steam API returned an error', ['path' => $path, 'query' => $query, 'status' => $response->status()]);

            return [];
        }

        $json = $response->json();

        if (! is_array($json)) {
            Log::warning('Steam API returned a body that is not JSON', ['path' => $path, 'query' => $query]);

            return [];
        }

        return $json;
    }
}
