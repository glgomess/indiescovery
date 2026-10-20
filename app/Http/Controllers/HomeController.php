<?php

namespace App\Http\Controllers;

use App\Services\Steam\SteamClient;
use App\Services\UpstreamUnavailable;
use Illuminate\Http\Request;

/** Temporary smoke endpoint that proves the Steam integration works for the signed-in user. */
class HomeController
{
    public function __invoke(Request $request, SteamClient $steam): string
    {
        $steamId = $request->session()->get('steam_id');
        $player = $steam->getPlayerSummary($steamId);
        $name = $player?->personaName ?? 'Unknown player';

        // getOwnedGames now throws rather than claiming an empty library during an outage (Rule #8).
        try {
            $games = $steam->getOwnedGames($steamId);
        } catch (UpstreamUnavailable) {
            return sprintf('%s: Steam is not answering right now, so we could not read your library.', $name);
        }

        return sprintf('%s owns %d games', $name, count($games));
    }
}
