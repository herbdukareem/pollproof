<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The agent app's version, from the X-App-Version header that builds from 2.0 send on every
 * request. Older builds send none and are treated as 1.x, so they keep today's behaviour.
 */
final class AppVersion
{
    public const HEADER = 'X-App-Version';

    /** The first build with the integration plan's field features. */
    public const FIELD_FEATURES = '2.0.0';

    public static function of(Request $request): ?string
    {
        $raw = trim((string) $request->header(self::HEADER, ''));

        return preg_match('/^\d+(\.\d+){0,2}/', $raw, $m) ? $m[0] : null;
    }

    public static function atLeast(Request $request, string $minimum): bool
    {
        $version = self::of($request);

        return $version !== null && version_compare($version, $minimum, '>=');
    }

    /** Stops a request from an app too old for a feature, with a message the agent can act on. */
    public static function require(Request $request, string $minimum = self::FIELD_FEATURES): void
    {
        abort_unless(self::atLeast($request, $minimum), 426, "This needs agent app {$minimum} or newer. Install the latest version from the link your supervisor sent.");
    }
}
