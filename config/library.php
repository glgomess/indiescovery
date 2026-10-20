<?php

/*
 * Steam library snapshot settings. See docs/internal_documentation.md, "Library sync".
 */
return [

    // How many days a stored library is trusted before a login refreshes it after the response.
    'resync_days' => env('LIBRARY_RESYNC_DAYS', 7),

    /*
     * Hard ceiling: past this, the refresh runs inline and the user waits. Insurance against
     * defer() never firing (PHP-FPM can kill the worker after flushing the response), which would
     * otherwise strand a user on a stale library silently and forever.
     */
    'max_stale_days' => env('LIBRARY_MAX_STALE_DAYS', 30),

    /*
     * Smallest fraction of the stored library an incoming response may carry before it is rejected
     * as truncated. Loose on purpose: refunds, family-share expiry and region changes really do
     * shrink libraries, so only a drop past this is treated as a Steam fault.
     */
    'min_retained' => env('LIBRARY_MIN_RETAINED', 0.5),

];
