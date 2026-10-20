<?php

namespace Tests\Feature;

use App\Services\Library\SteamLibrary;
use App\Services\Steam\SteamClient;
use App\Services\UpstreamUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Covers the Steam Web API client against faked upstream responses, including the failure modes Steam actually produces. */
class SteamClientTest extends TestCase
{
    private const STEAM_ID = '76561197960287930';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.steam.key' => 'test-key']);
    }

    /** Maps a normal GetOwnedGames payload into SteamGame objects, including the derived icon URL. */
    public function test_it_maps_owned_games(): void
    {
        Http::fake(['*/GetOwnedGames/*' => Http::response([
            'response' => [
                'game_count' => 2,
                'games' => [
                    ['appid' => 440, 'name' => 'Team Fortress 2', 'playtime_forever' => 120, 'playtime_2weeks' => 30, 'img_icon_url' => 'e3f595a92552da3d664ad00277fad2107345f743'],
                    ['appid' => 570, 'name' => 'Dota 2', 'playtime_forever' => 0, 'img_icon_url' => ''],
                ],
            ],
        ])]);

        $library = app(SteamClient::class)->getOwnedGames(self::STEAM_ID);
        $games = $library->games;

        $this->assertInstanceOf(SteamLibrary::class, $library);
        $this->assertFalse($library->private);
        $this->assertSame(2, $library->count());
        $this->assertCount(2, $games);
        $this->assertSame(440, $games[0]->appId);
        $this->assertSame('Team Fortress 2', $games[0]->name);
        $this->assertSame(120, $games[0]->playtimeForeverMinutes);
        $this->assertSame(30, $games[0]->playtimeTwoWeeksMinutes);
        $this->assertSame(
            'https://media.steampowered.com/steamcommunity/public/images/apps/440/e3f595a92552da3d664ad00277fad2107345f743.jpg',
            $games[0]->iconUrl
        );

        $this->assertNull($games[1]->playtimeTwoWeeksMinutes);
        $this->assertNull($games[1]->iconUrl, 'blank img_icon_url must not produce a broken URL');
    }

    /** A private profile answers with a bare response object, which must be flagged private, not read as no games. */
    public function test_private_profile_is_flagged_private(): void
    {
        Http::fake(['*/GetOwnedGames/*' => Http::response(['response' => new \stdClass])]);

        $library = app(SteamClient::class)->getOwnedGames(self::STEAM_ID);

        $this->assertTrue($library->private);
        $this->assertSame([], $library->games);
    }

    /** A public library with no games is a real answer: no games, and not private. */
    public function test_empty_public_library_is_not_private(): void
    {
        Http::fake(['*/GetOwnedGames/*' => Http::response(['response' => ['game_count' => 0]])]);

        $library = app(SteamClient::class)->getOwnedGames(self::STEAM_ID);

        $this->assertFalse($library->private, 'game_count present means Steam answered, so this is genuinely empty');
        $this->assertSame([], $library->games);
    }

    /**
     * A Steam 5xx must be distinguishable from an empty library, or a write path would persist "owns
     * nothing" during an outage and wipe a real library.
     */
    public function test_steam_outage_throws_instead_of_reporting_an_empty_library(): void
    {
        Http::fake(['*/GetOwnedGames/*' => Http::response('gateway down', 500)]);

        $this->expectException(UpstreamUnavailable::class);
        app(SteamClient::class)->getOwnedGames(self::STEAM_ID);
    }

    /** A timeout or DNS failure is also "Steam did not answer", not "the user owns nothing". */
    public function test_transport_failure_throws(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $this->expectException(UpstreamUnavailable::class);
        app(SteamClient::class)->getOwnedGames(self::STEAM_ID);
    }

    /** A revoked or missing API key answers 403; reading that as an empty library would wipe every user. */
    public function test_rejected_api_key_throws(): void
    {
        Http::fake(['*/GetOwnedGames/*' => Http::response('Forbidden', 403)]);

        $this->expectException(UpstreamUnavailable::class);
        app(SteamClient::class)->getOwnedGames(self::STEAM_ID);
    }

    /** Maps a GetPlayerSummaries payload into a SteamPlayer, keeping optional fields nullable. */
    public function test_it_maps_player_summary(): void
    {
        Http::fake(['*/GetPlayerSummaries/*' => Http::response([
            'response' => ['players' => [[
                'steamid' => self::STEAM_ID,
                'personaname' => 'Robin',
                'profileurl' => 'https://steamcommunity.com/id/robinwalker/',
                'avatarfull' => 'https://avatars.steamstatic.com/full.jpg',
                'loccountrycode' => 'US',
                'lastlogoff' => 1234567890,
            ]]],
        ])]);

        $player = app(SteamClient::class)->getPlayerSummary(self::STEAM_ID);

        $this->assertNotNull($player);
        $this->assertSame('Robin', $player->personaName);
        $this->assertSame('US', $player->countryCode);
        $this->assertSame(1234567890, $player->lastLogoff);
        $this->assertNull($player->timeCreated, 'absent timecreated must be null, not 0');
    }

    /** An unknown or delisted steam id yields an empty players array, which must map to null. */
    public function test_unknown_player_returns_null(): void
    {
        Http::fake(['*/GetPlayerSummaries/*' => Http::response(['response' => ['players' => []]])]);

        $this->assertNull(app(SteamClient::class)->getPlayerSummary(self::STEAM_ID));
    }

    /** The summary is display-only, so an outage degrades to null rather than throwing. */
    public function test_player_summary_survives_steam_outage(): void
    {
        Http::fake(['*/GetPlayerSummaries/*' => Http::response('', 503)]);

        $this->assertNull(app(SteamClient::class)->getPlayerSummary(self::STEAM_ID));
    }

    /** The crawl treats a null page as "stop and retry next run", so getAppList degrades rather than throwing. */
    public function test_app_list_survives_steam_outage(): void
    {
        Http::fake(['*/GetAppList/*' => Http::response('', 503)]);

        $this->assertNull(app(SteamClient::class)->getAppList(null, null, 100));
    }
}
