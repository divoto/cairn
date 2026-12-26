<?php

declare(strict_types=1);

namespace Divoto\Cairn\Http\Controllers;

use Carbon\CarbonImmutable;
use Divoto\Cairn\Contracts\Ingest;
use Divoto\Cairn\Contracts\Storage;
use Divoto\Cairn\Enums\EntryType;
use Divoto\Cairn\Enums\ScreenClass;
use Divoto\Cairn\Privacy\PrivacyGate;
use Divoto\Cairn\Recording\EntryFactory;
use Divoto\Cairn\Support\Beacon;
use Divoto\Cairn\Support\Binary;
use Divoto\Cairn\Support\Tables;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Receives the optional beacon's measurements.
 *
 * This is the only endpoint in Cairn that accepts data from a browser, which
 * makes it the only place a stranger can try to write to the analytics tables.
 * It is treated accordingly:
 *
 * 1. **The request must come from this site.** The route runs without the
 *    CSRF check, because `sendBeacon()` cannot carry a token, so the browser's
 *    own `Sec-Fetch-Site` and `Origin` headers stand in for it: a browser
 *    sets them and a page cannot forge them, and a POST that names another
 *    site as its source is dropped.
 * 2. **The privacy gate runs next.** A visitor who sent DNT, GPC or opted out
 *    is not measured here either.
 * 3. **Every field is validated and clamped.** Nothing is stored as sent.
 * 4. **The payload must match a real pageview.** The visitor hash is derived
 *    from the request itself, never taken from the body, and an entry for that
 *    visitor and URL must already exist within the last few minutes. Without
 *    that, anyone could POST arbitrary numbers for arbitrary pages.
 * 5. **One submission per page view.** A replay is dropped rather than
 *    doubling a page's measurements.
 * 6. **Rate limited per visitor.**
 *
 * The response is always 204, whatever happened. Telling a caller which of the
 * checks rejected them would turn this into an oracle for probing the rest.
 */
final readonly class CollectController
{
    /**
     * How long after a pageview its measurements are still accepted.
     *
     * Long enough for somebody to read a page and close the tab; short enough
     * that a captured payload is not replayable an hour later.
     */
    private const WINDOW_MINUTES = 60;

    /**
     * How many submissions one visitor may make per minute.
     */
    private const RATE_LIMIT = 60;

    public function __construct(
        private PrivacyGate $gate,
        private EntryFactory $entries,
        private DatabaseManager $database,
        private Cache $cache,
        private Config $config,
        private Ingest $ingest,
        private Storage $storage,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $this->collect($request);
        } catch (Throwable $e) {
            report($e);
        }

        return new JsonResponse(null, 204);
    }

    private function collect(Request $request): void
    {
        if ($this->config->get('cairn.enabled') !== true) {
            return;
        }

        $outbound = $request->json('outbound') !== null;

        if ($outbound ? ! Beacon::recordsOutbound() : ! Beacon::measures()) {
            return;
        }

        if (! $this->fromThisSite($request)) {
            return;
        }

        if (! $this->gate->allows($request)) {
            return;
        }

        if ($outbound) {
            $this->collectOutbound($request);

            return;
        }

        $payload = $this->validate($request);

        if ($payload === null) {
            return;
        }

        // Derived from the request, never read from the body. A body-supplied
        // identity would let anyone attribute measurements to anyone.
        $visitor = $this->entries->visitorFor($request);

        if (! $this->withinRateLimit($visitor)) {
            return;
        }

        $entryId = $this->recentEntryId($visitor, $payload['url']);

        if ($entryId === null) {
            return;
        }

        if (! $this->firstSubmission($visitor, $entryId)) {
            return;
        }

        $this->apply($entryId, $payload);
    }

    /**
     * Record a link followed to another site.
     *
     * Held to the same proof as a measurement: the visitor must have a
     * pageview of the page they say they clicked on, recorded by the server
     * within the hour.
     */
    private function collectOutbound(Request $request): void
    {
        $host = $this->outboundHost($request);
        $url = $this->path($request->json('url'));

        if ($host === null || $url === null) {
            return;
        }

        $visitor = $this->entries->visitorFor($request);

        if (! $this->withinRateLimit($visitor) || ! $this->hasViewed($visitor, $url)) {
            return;
        }

        $this->ingest->record($this->entries->outbound($request, $host, $url));
        $this->ingest->digest($this->storage);
    }

    /**
     * The host a click led to, or null if what was sent is not one.
     *
     * A host name and nothing else. A whole URL can carry a token or name a
     * person, so one sent here is refused rather than trimmed, and an IP
     * address is refused because Cairn stores none of any kind.
     */
    private function outboundHost(Request $request): ?string
    {
        $host = $request->json('outbound');

        if (! is_string($host) || strlen($host) > 190) {
            return null;
        }

        $host = strtolower($host);

        // Labels of letters, digits and hyphens, ending in one that is not
        // a number — which is also what no IPv4 address does.
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host) !== 1) {
            return null;
        }

        return $host === strtolower($request->getHost()) ? null : $host;
    }

    /**
     * Whether the server recorded this visitor viewing a page recently.
     */
    private function hasViewed(string $visitor, string $url): bool
    {
        return $this->recentViews($visitor)
            ->distinct()
            ->pluck('url')
            ->contains(static fn (mixed $viewed): bool => self::isPage($viewed, $url));
    }

    /**
     * The pageviews the server recorded for this visitor within the window.
     */
    private function recentViews(string $visitor): Builder
    {
        $connection = $this->connection();

        return $connection
            ->table(Tables::entries())
            ->where('visitor', Binary::bind($connection, $visitor))
            ->where('type', EntryType::Pageview->value)
            ->where('occurred_at', '>=', CarbonImmutable::now('UTC')->subMinutes(self::WINDOW_MINUTES)->toDateTimeString());
    }

    /**
     * Whether a recorded URL is the page the browser named.
     *
     * A page reached through a campaign link is stored with its UTM
     * parameters and the browser reports the path alone, so the paths are what
     * is compared. That is done here rather than in SQL because the set is one
     * visitor's last hour, and engines disagree on how to escape a LIKE.
     */
    private static function isPage(mixed $viewed, string $url): bool
    {
        return is_string($viewed) && explode('?', $viewed)[0] === $url;
    }

    /**
     * Whether the browser says this POST was made by a page on this site.
     *
     * `Sec-Fetch-Site` is set by the browser on every request and cannot be
     * written by script, so it is believed when present. `Origin` is the
     * older equivalent and is compared by host alone: behind a proxy the
     * scheme Laravel sees is not always the one the visitor used, and a
     * mismatch there would drop every honest measurement on such a site.
     *
     * A request carrying neither header is let through. Nothing in a browser
     * omits both on a POST, so the only such caller is a script, and a script
     * can set whichever headers it likes — the checks that follow are the
     * ones that bound what a script can do.
     */
    private function fromThisSite(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');

        if (is_string($site) && $site !== '') {
            return $site === 'same-origin';
        }

        $origin = $request->headers->get('Origin');

        if (! is_string($origin) || $origin === '') {
            return true;
        }

        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, $request->getHost()) === 0;
    }

    /**
     * Read the payload, rejecting anything that is not exactly what the beacon
     * sends.
     *
     * @return array{url: string, seconds: int, scroll: int, screen: ScreenClass, lcp: int|null, inp: int|null, cls: int|null}|null
     */
    private function validate(Request $request): ?array
    {
        $data = $request->json()->all();

        // @codeCoverageIgnoreStart
        // Request::json() casts the decoded body to an array before this ever
        // sees it — (array) on a scalar or null still produces an array — so
        // there is no input that reaches here as anything else.
        if (! is_array($data)) {
            return null;
        }
        // @codeCoverageIgnoreEnd

        $url = $this->path($data['url'] ?? null);

        if ($url === null) {
            return null;
        }

        $seconds = $this->integer($data['seconds'] ?? null, 1, 43200);

        if ($seconds === null) {
            return null;
        }

        return [
            'url' => $url,
            'seconds' => $seconds,
            'scroll' => $this->integer($data['scroll'] ?? null, 0, 100) ?? 0,
            // The exact viewport width never reaches a column: it is bucketed
            // here and the original is discarded.
            'screen' => ScreenClass::fromWidth($this->integer($data['viewport'] ?? null, 0, 20000) ?? 0),
            ...$this->vitals($data),
        ];
    }

    /**
     * Read the page a submission is about, or null if it is not one.
     *
     * A path, not a URL. Anything with a scheme or a host is either a mistake
     * or an attempt to record a page on another site.
     */
    private function path(mixed $url): ?string
    {
        if (! is_string($url) || ! str_starts_with($url, '/') || str_contains($url, '//')) {
            return null;
        }

        return mb_substr($url, 0, 512);
    }

    /**
     * The id of this visitor's most recent unmeasured pageview of a URL.
     *
     * This is what ties a measurement to something the server already saw.
     * Pageviews only: an event or an outbound click carries the URL of the page
     * it happened on, and is newer than the pageview the numbers belong to.
     * Returns the id rather than a row, so nothing downstream has to reason
     * about an untyped database object.
     */
    private function recentEntryId(string $visitor, string $url): int|string|null
    {
        $id = $this->recentViews($visitor)
            ->whereNull('time_on_page')
            ->orderByDesc('occurred_at')
            ->pluck('url', 'id')
            ->filter(static fn (mixed $viewed): bool => self::isPage($viewed, $url))
            ->keys()
            ->first();

        return is_int($id) || is_string($id) ? $id : null;
    }

    /**
     * Whether this entry has already been measured.
     */
    private function firstSubmission(string $visitor, int|string $entryId): bool
    {
        $key = 'cairn:collected:'.bin2hex($visitor).':'.$entryId;

        return $this->cache->add($key, 1, self::WINDOW_MINUTES * 60);
    }

    /**
     * Whether this visitor is within their submission budget.
     */
    private function withinRateLimit(string $visitor): bool
    {
        $key = 'cairn:collect-rate:'.bin2hex($visitor).':'.CarbonImmutable::now('UTC')->format('YmdHi');

        $count = $this->cache->get($key);
        $count = is_numeric($count) ? (int) $count : 0;

        if ($count >= self::RATE_LIMIT) {
            return false;
        }

        $this->cache->put($key, $count + 1, 120);

        return true;
    }

    /**
     * Write the measurements onto the entry the server already recorded.
     *
     * An update rather than a new row: the beacon is adding what the server
     * could not see about a pageview, not reporting a second pageview.
     *
     * @param  array{url: string, seconds: int, scroll: int, screen: ScreenClass, lcp: int|null, inp: int|null, cls: int|null}  $payload
     */
    private function apply(int|string $entryId, array $payload): void
    {
        $this->connection()
            ->table(Tables::entries())
            ->where('id', $entryId)
            ->update([
                'time_on_page' => $payload['seconds'],
                'scroll_depth' => $payload['scroll'],
                'screen_class' => $payload['screen']->value,
                'lcp_ms' => $payload['lcp'],
                'inp_ms' => $payload['inp'],
                'cls_milli' => $payload['cls'],
            ]);
    }

    /**
     * Read the three Core Web Vitals out of a payload.
     *
     * Every value is optional and out-of-range values become null rather than
     * rejecting the submission — the time on page in the same body is still
     * worth keeping, and a beacon cached from an earlier release sends these
     * fields with nothing in them.
     *
     * **LCP decides whether any of them were measured.** The beacon initialises
     * the values to zero, so a browser with no performance observers at all
     * submits `lcp: 0, inp: 0, cls: 0` — which is indistinguishable, field by
     * field, from a page that painted instantly, was never clicked and never
     * shifted.
     *
     * That ambiguity only matters for CLS, where zero is the *best* possible
     * score rather than a missing one. Treating every such visit as a perfect
     * CLS would swamp the good-share with scores nobody measured, and dropping
     * every genuine zero would do the opposite. LCP breaks the tie: it is
     * non-zero whenever the observers ran at all, so a zero CLS beside a real
     * LCP is a page that truly did not shift, and a zero CLS on its own is a
     * browser that was not watching.
     *
     * Only Chromium has all three observers. Firefox and Safari report LCP
     * without layout shift, so the beacon sends `cls: null` wherever that
     * observer is missing, and a null here stays null rather than becoming a
     * perfect score.
     *
     * INP needs no such rule. Zero there means nobody interacted, which is
     * genuinely nothing to report either way.
     *
     * @param  array<mixed>  $data
     * @return array{lcp: int|null, inp: int|null, cls: int|null}
     */
    private function vitals(array $data): array
    {
        $lcp = $this->integer($data['lcp'] ?? null, 1, 60000);

        if ($lcp === null) {
            return ['lcp' => null, 'inp' => null, 'cls' => null];
        }

        return [
            'lcp' => $lcp,
            'inp' => $this->integer($data['inp'] ?? null, 1, 60000),
            // Stored as thousandths so the rollup sums integers rather than
            // accumulating float error across a bucket.
            'cls' => $this->milli($data['cls'] ?? null, 10.0),
        ];
    }

    /**
     * Read a ratio as thousandths, or null if it is not one.
     *
     * Zero is kept. A page that never shifted scored zero, and that is a
     * measurement — the caller has already established that something was
     * measuring.
     */
    private function milli(mixed $value, float $max): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        if ($number < 0.0 || $number > $max) {
            return null;
        }

        return (int) round($number * 1000);
    }

    /**
     * Read an integer within bounds, or null if it is not one.
     */
    private function integer(mixed $value, int $min, int $max): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (int) $value;

        return $number >= $min && $number <= $max ? $number : null;
    }

    private function connection(): Connection
    {
        return $this->database->connection(Tables::connection());
    }
}
