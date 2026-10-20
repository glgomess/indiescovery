<?php

namespace App\Services\Library;

use Illuminate\Support\Carbon;

/** Whether a stored library needs resyncing, and whether the user should wait for it. */
enum LibraryFreshness
{
    /** No stored library: sync inline, so the user's first page is not empty. */
    case NEVER;

    /** Older than the hard ceiling: sync inline, because defer() may not be running at all. */
    case FORCE_INLINE;

    /** Older than the resync window: sync after the response, so the user does not wait. */
    case STALE;

    /** Inside the resync window: do nothing, and make no Steam call. */
    case FRESH;

    /** Classifies a library last synced at $syncedAt against the resync window and the hard ceiling. */
    public static function for(?Carbon $syncedAt, int $resyncDays, int $maxStaleDays): self
    {
        if ($syncedAt === null) {
            return self::NEVER;
        }

        return match (true) {
            $syncedAt->lt(now()->subDays($maxStaleDays)) => self::FORCE_INLINE,
            $syncedAt->lt(now()->subDays($resyncDays)) => self::STALE,
            default => self::FRESH,
        };
    }

    /** True when a Steam call is warranted. */
    public function needsSync(): bool
    {
        return $this !== self::FRESH;
    }

    /** True when the user must wait for the sync rather than have it run after the response. */
    public function blocksResponse(): bool
    {
        return $this === self::NEVER || $this === self::FORCE_INLINE;
    }
}
