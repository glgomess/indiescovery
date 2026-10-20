<?php

namespace Tests\Unit;

use App\Services\Library\LibraryFreshness;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * Covers the four sync decisions.
 *
 * This is the one unit test in the library code: defer() runs inline under PHPUnit, so a feature
 * test cannot tell a deferred sync from an inline one. Asserting the decision is the only way to
 * cover the branches.
 */
class LibraryFreshnessTest extends TestCase
{
    private const RESYNC_DAYS = 7;

    private const MAX_STALE_DAYS = 30;

    /** Resolves the freshness of a library last synced $daysAgo, or never when null. */
    private function at(?int $daysAgo): LibraryFreshness
    {
        return LibraryFreshness::for(
            $daysAgo === null ? null : Carbon::now()->subDays($daysAgo),
            self::RESYNC_DAYS,
            self::MAX_STALE_DAYS,
        );
    }

    /** A user who has never synced must sync inline, so their first page already has a library. */
    public function test_never_synced_is_inline(): void
    {
        $this->assertSame(LibraryFreshness::NEVER, $this->at(null));
    }

    /** Inside the resync window there is nothing to do and no Steam call to make. */
    public function test_inside_the_window_is_fresh(): void
    {
        $this->assertSame(LibraryFreshness::FRESH, $this->at(0));
        $this->assertSame(LibraryFreshness::FRESH, $this->at(self::RESYNC_DAYS - 1));
    }

    /** Past the window the refresh is deferred, so a returning user never waits for Steam. */
    public function test_past_the_window_is_deferred(): void
    {
        $this->assertSame(LibraryFreshness::STALE, $this->at(self::RESYNC_DAYS + 1));
        $this->assertSame(LibraryFreshness::STALE, $this->at(self::MAX_STALE_DAYS - 1));
    }

    /**
     * Past the ceiling the sync runs inline even though deferring would be nicer.
     *
     * This is the insurance against defer() never firing: PHP-FPM may kill the worker after
     * flushing the response, which would silently strand a user on a stale library forever.
     */
    public function test_past_the_ceiling_is_forced_inline(): void
    {
        $this->assertSame(LibraryFreshness::FORCE_INLINE, $this->at(self::MAX_STALE_DAYS + 1));
    }

    /** Only FRESH means "do nothing"; the test exists so a new case cannot silently skip the sync. */
    public function test_every_case_but_fresh_syncs(): void
    {
        foreach (LibraryFreshness::cases() as $case) {
            $this->assertSame($case !== LibraryFreshness::FRESH, $case->needsSync(), $case->name);
        }
    }
}
