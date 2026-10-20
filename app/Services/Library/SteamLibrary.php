<?php

namespace App\Services\Library;

use App\Services\Steam\SteamGame;

/**
 * One answer from Steam about what a user owns: the games, plus whether the profile hid them.
 *
 * Exists so an empty list carries its reason. A private profile and an empty public library both
 * come back with no games, and the sync must store library_private rather than show a blank page
 * with no explanation. Steam not answering at all is not represented here -- that throws
 * UpstreamUnavailable, because it is not an answer.
 */
final readonly class SteamLibrary
{
    /** @param  list<SteamGame>  $games */
    public function __construct(
        public array $games,
        public bool $private = false,
    ) {}

    /** The answer for a profile whose game details are not public: no games, and we know why. */
    public static function private(): self
    {
        return new self([], private: true);
    }

    /** How many games the user owns, for the shrink guard and for display. */
    public function count(): int
    {
        return count($this->games);
    }
}
