<?php

declare(strict_types=1);

namespace Divoto\Cairn\Support;

use Divoto\Cairn\Recorders\ClientMetrics;
use Divoto\Cairn\Recorders\OutboundLinks;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Renders the beacon's script tag.
 *
 * Inlined rather than served from a file: it is well under 2KB, so a separate
 * request would cost more than the script does, and inlining means it cannot
 * break when a deployment forgets to republish assets after an upgrade.
 *
 * Inlining does mean a `script-src` Content Security Policy needs to allow it.
 * See {@see self::cspHash()} — Cairn gives you the hash rather than telling you
 * to add 'unsafe-inline', which would weaken the policy for everything else on
 * the page.
 */
final class Beacon
{
    /**
     * The packaged, minified beacon.
     */
    private const SCRIPT = 'cairn.min.js';

    /**
     * The part that reports outbound links, sent only when they are recorded.
     *
     * A file of its own so that a site which has not asked for it does not
     * carry it on every page.
     */
    private const OUTBOUND = 'cairn-outbound.min.js';

    /**
     * The tag to place before `</body>`, or an empty string when the beacon is
     * switched off.
     */
    public static function tag(): string
    {
        if (! self::enabled()) {
            return '';
        }

        $script = self::script();

        if ($script === '') {
            return '';
        }

        return sprintf(
            '<script data-cairn-endpoint="%s">%s</script>',
            htmlspecialchars(self::endpoint(), ENT_QUOTES),
            $script,
        );
    }

    /**
     * The `script-src` hash for a Content Security Policy.
     *
     *     script-src 'self' '<?= Beacon::cspHash() ?>';
     */
    public static function cspHash(): string
    {
        $script = self::script();

        return $script === '' ? '' : "'sha256-".base64_encode(hash('sha256', $script, true))."'";
    }

    /**
     * Where the beacon posts its measurements.
     */
    public static function endpoint(): string
    {
        $path = app(Config::class)->get('cairn.dashboard.path');

        return '/'.trim(is_string($path) && $path !== '' ? $path : 'cairn', '/').'/collect';
    }

    /**
     * Whether the beacon should be emitted at all.
     */
    public static function enabled(): bool
    {
        return self::measures() || self::recordsOutbound();
    }

    /**
     * Whether page measurements are recorded.
     */
    public static function measures(): bool
    {
        $config = app(Config::class);

        return $config->get('cairn.enabled') === true
            && $config->get('cairn.recorders.'.ClientMetrics::class.'.enabled') !== false;
    }

    /**
     * Whether links to other sites are recorded. Off unless switched on.
     */
    public static function recordsOutbound(): bool
    {
        $config = app(Config::class);

        return $config->get('cairn.enabled') === true
            && $config->get('cairn.recorders.'.OutboundLinks::class.'.enabled') === true;
    }

    /**
     * The minified source of whichever parts are switched on.
     */
    private static function script(): string
    {
        return implode('', array_map(self::read(...), [
            ...(self::measures() ? [self::SCRIPT] : []),
            ...(self::recordsOutbound() ? [self::OUTBOUND] : []),
        ]));
    }

    /**
     * A script by file name: the published copy if there is one, or else the
     * packaged one.
     */
    private static function read(string $file): string
    {
        foreach ([public_path('vendor/cairn/'.$file), __DIR__.'/../../resources/dist/'.$file] as $path) {
            if (is_file($path)) {
                return trim((string) file_get_contents($path));
            }
        }

        return '';
    }
}
