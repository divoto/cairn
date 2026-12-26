<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Divoto\Cairn\Contracts\Presence;
use Divoto\Cairn\Contracts\Storage;
use Divoto\Cairn\Contracts\UniqueCounter;
use Divoto\Cairn\Data\Entry;
use Divoto\Cairn\Data\ReportRow;
use Divoto\Cairn\Enums\Dimension;
use Divoto\Cairn\Enums\EntryType;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Enums\Period;
use Divoto\Cairn\Enums\ScreenClass;
use Divoto\Cairn\Facades\Cairn;
use Divoto\Cairn\Recorders\ClientMetrics;
use Divoto\Cairn\Reporting\Report;
use Divoto\Cairn\Support\Binary;
use Divoto\Cairn\Support\Tables;
use Divoto\Cairn\Widgets\Filters;
use Divoto\Cairn\Widgets\Shipped\ExitPages;
use Divoto\Cairn\Widgets\Shipped\LandingPages;
use Divoto\Cairn\Widgets\Shipped\Languages;
use Divoto\Cairn\Widgets\Shipped\Overview;
use Divoto\Cairn\Widgets\Shipped\ScreenSizes;
use Divoto\Cairn\Widgets\Shipped\SlowestRoutes;
use Divoto\Cairn\Widgets\Shipped\TopRoutes;
use Divoto\Cairn\Widgets\Shipped\WebVitals;
use Divoto\Cairn\Widgets\Widget;
use Divoto\Cairn\Widgets\WidgetLayout;
use Divoto\Cairn\Widgets\WidgetRegistry;
use Divoto\Cairn\Widgets\WidgetSchema;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

/**
 * A widget whose query fails, to prove a broken panel cannot take the page
 * down with it.
 */
final class BrokenWidget extends Widget
{
    public function key(): string
    {
        return 'broken';
    }

    public function title(): string
    {
        return 'Broken';
    }

    public function query(Filters $filters): Report
    {
        // Url is recordable but never rolled up, so this throws.
        return $this->report($filters)->groupBy(Dimension::Url);
    }

    public function schema(): WidgetSchema
    {
        return new WidgetSchema(
            layout: WidgetLayout::Table,
            dimension: 'url',
        );
    }
}

beforeEach(function (): void {
    // The gate defaults to local-only, which is what the suite runs as.
    Gate::define('viewCairn', fn (mixed $user = null): bool => true);
});

function seedTraffic(): void
{
    $today = CarbonImmutable::now('UTC')->startOfDay()->addHours(9);

    foreach ([
        ['pricing.index', 'GB'],
        ['pricing.index', 'GB'],
        ['pricing.index', 'DE'],
        ['home.index', 'GB'],
        ['docs.index', 'FR'],
    ] as $index => [$route, $country]) {
        /** @var Collection<int, Entry> $collection */
        $collection = new Collection([new Entry(
            occurredAt: $today->addMinutes($index),
            type: EntryType::Pageview,
            visitor: random_bytes(16),
            route: $route,
            url: '/'.$route,
            country: $country,
            durationMs: 20,
        )]);

        app(Storage::class)->store($collection);
    }

    app(UniqueCounter::class)->add($today->format('Y-m-d'), 'overall', random_bytes(16));
    app(UniqueCounter::class)->add($today->format('Y-m-d'), 'overall', random_bytes(16));

    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Day);
    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Hour);
}

/*
|--------------------------------------------------------------------------
| The gate
|--------------------------------------------------------------------------
|
| An analytics dashboard reachable by anyone who guesses the URL is a data
| leak, so the shipped default denies everybody outside the local environment
| — the same stance Telescope and Pulse take.
|
*/

it('denies access when the gate refuses', function (): void {
    Gate::define('viewCairn', fn (mixed $user = null): bool => false);

    cairnTest()->get('/cairn')->assertForbidden();
});

it('allows access when the gate permits', function (): void {
    cairnTest()->get('/cairn')->assertOk();
});

it('returns 403 rather than redirecting to a login page', function (): void {
    Gate::define('viewCairn', fn (mixed $user = null): bool => false);

    // A redirect would confirm the dashboard exists at that URL.
    cairnTest()->get('/cairn')->assertStatus(403)->assertHeaderMissing('Location');
});

/*
|--------------------------------------------------------------------------
| Rendering
|--------------------------------------------------------------------------
*/

it('renders the dashboard with data', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Cairn')
        ->assertSee('Overview')
        ->assertSee('Top routes')
        ->assertSee('pricing.index');
});

/**
 * A route name is the longest value on the dashboard, so its panel takes the
 * whole row — and a wide panel in the middle of the grid leaves a gap beside
 * the narrow panel before it, so it sits with the feed at the end.
 */
it('draws top routes as a full-width panel above the activity feed', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn')->assertOk()->getContent());

    preg_match('/<section class="([^"]*)"\s+aria-labelledby="w-top-routes"/', $html, $panel);

    expect($panel[1] ?? '')->toContain('panel-wide')
        ->and(strpos($html, 'w-top-routes'))->toBeLessThan((int) strpos($html, 'w-activity-feed'));
});

/**
 * "PK" is what a geo database returns; it is not what anybody wants to read.
 */
it('names a country rather than showing its code', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('United Kingdom')
        ->assertSee('Germany')
        ->assertDontSee('>GB<', false);
});

it('names the country in an active filter chip too', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn?country=GB')
        ->assertOk()
        ->assertSee('Remove the country filter')
        ->assertSee('United Kingdom');
});

it('renders on an installation with no data at all', function (): void {
    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Nothing recorded in this period');
});

it('tells search engines not to index it', function (): void {
    cairnTest()->get('/cairn')->assertOk()->assertSee('noindex, nofollow', false);
});

/**
 * The acceptance criterion: the dashboard is fully readable with scripting
 * disabled. Filters are links, the chart is inline SVG, and the only script on
 * the page remembers a theme preference.
 */
it('needs no JavaScript to be read', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn')->assertOk()->getContent());

    // Every filter is a link, not a handler.
    expect($html)->toContain('href')
        ->and($html)->toContain('<svg')
        ->and($html)->not->toContain('onclick=')
        ->and($html)->not->toContain('onchange=');

    // One script block, and the dashboard renders identically without it.
    expect(substr_count($html, '<script'))->toBe(1);
});

/**
 * A line drawn as an image is unreadable to a screen reader and unusable to
 * anyone who wants the figures.
 */
it('gives every chart a table equivalent', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Show these figures as a table')
        ->assertSee('Pageviews and visitors per');
});

it('labels the chart for a screen reader', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn')->assertOk()->assertSee('role="img"', false);
});

it('ships both light and dark themes', function (): void {
    $html = asString(cairnTest()->get('/cairn')->assertOk()->getContent());

    expect($html)->toContain('prefers-color-scheme: dark')
        ->and($html)->toContain('[data-theme="dark"]')
        ->and($html)->toContain('[data-theme="light"]');
});

/*
|--------------------------------------------------------------------------
| Filters
|--------------------------------------------------------------------------
*/

it('keeps every filter in the query string', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn?range=7d')
        ->assertOk()
        ->assertSee('range=7d', false);
});

it('marks the selected range', function (): void {
    cairnTest()->get('/cairn?range=7d')->assertOk()->assertSee('aria-current="true"', false);
});

it('opens on today, charted by the hour', function (): void {
    $filters = Filters::fromRequest(Request::create('/cairn'));

    expect($filters->range)->toBe('today')
        ->and($filters->interval())->toBe(Period::Hour)
        ->and($filters->rangeLabel())->toBe('Today');
});

it('falls back to the default range for an unknown one', function (): void {
    $filters = Filters::fromRequest(Request::create('/cairn?range=nonsense'));

    expect($filters->range)->toBe('today');
});

it('shows a removable chip for an active filter', function (): void {
    seedTraffic();

    cairnTest()->get('/cairn?route=pricing.index')
        ->assertOk()
        ->assertSee('Remove the route filter');
});

/*
|--------------------------------------------------------------------------
| Narrowing to one dimension
|--------------------------------------------------------------------------
|
| Clicking a country used to change nothing but the country panel itself: the
| chip appeared, the URL carried the value, and every headline number stayed
| site-wide. The rollup does hold pageviews per country, so the totals and the
| chart can honour the filter; the session metrics and the visitor count were
| never measured at that grain and are withheld rather than guessed at.
|
*/

it('narrows the headline totals and the chart to the selected country', function (): void {
    seedTraffic();

    $overview = app(Overview::class);
    $filters = new Filters(range: 'today', country: 'GB');

    // Three of the five seeded pageviews came from GB.
    expect($overview->rows($filters)->first()?->metric(Metric::Pageviews))->toBe(3.0)
        ->and($overview->series($filters)->sum(
            fn (ReportRow $row): float => $row->metric(Metric::Pageviews) ?? 0.0
        ))->toBe(3.0);
});

/**
 * Sessions live in `cairn_sessions`, which has no dimension columns, so there
 * is no such number as "sessions from Germany". Reporting the site's figure
 * under the country's heading, or a zero that reads as "none", would both be
 * claims the data does not support.
 */
it('withholds the metrics that were never measured per country', function (): void {
    seedTraffic();

    $row = app(Overview::class)->rows(new Filters(range: 'today', country: 'GB'))->first();

    expect($row?->metric(Metric::Pageviews))->toBe(3.0)
        ->and($row?->metric(Metric::Sessions))->toBeNull()
        ->and($row?->metric(Metric::Visitors))->toBeNull()
        ->and($row?->metric(Metric::BounceRate))->toBeNull();
});

it('renders a withheld metric as an em dash rather than a zero', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn?range=today&country=GB')->assertOk()->getContent());

    // The pageview figure is the country's, and the stats it cannot answer
    // are blank rather than reading as a measured nothing.
    expect($html)->toContain('—')
        ->and($html)->toContain('Remove the country filter');
});

/**
 * The panels the filter cannot reach are the ones grouped by another
 * dimension. They keep showing site-wide numbers — there is no other number
 * to show — so they say as much rather than letting the chip imply otherwise.
 */
it('marks the panels a filter cannot narrow as site-wide', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn?country=GB')->assertOk()->getContent());

    expect($html)->toContain('not narrowed by the country filter');

    // The countries panel is the one panel the filter does reach.
    preg_match('/w-countries.*?<\/div>/s', $html, $panel);
    expect($panel[0] ?? '')->not->toContain('not narrowed by');
});

/**
 * Routes and channels are clickable for the same reason countries are, and go
 * down the same path. A channel value is an int-backed enum, so the link
 * carries its stored value rather than its label — worth a test, because a
 * mismatch between what the link writes and what the rollup key holds is
 * invisible until the numbers come back empty.
 */
it('narrows the headline totals for every clickable dimension', function (Filters $filters, float $expected): void {
    seedTraffic();

    expect(app(Overview::class)->rows($filters)->first()?->metric(Metric::Pageviews))
        ->toBe($expected);
})->with([
    // Of the five seeded pageviews: three from GB, three on pricing.index.
    'country' => [fn (): Filters => new Filters(range: 'today', country: 'GB'), 3.0],
    'route' => [fn (): Filters => new Filters(range: 'today', route: 'pricing.index'), 3.0],
]);

/**
 * Visitors are counted per route as traffic arrives but never per country, so
 * the same click on two different panels honestly gives different answers.
 */
it('shows a visitor count for a route filter but not for a country', function (): void {
    seedTraffic();

    $overview = app(Overview::class);

    expect($overview->rows(new Filters(range: 'today', route: 'pricing.index'))
        ->first()?->metric(Metric::Visitors))->not->toBeNull()
        ->and($overview->rows(new Filters(range: 'today', country: 'GB'))
            ->first()?->metric(Metric::Visitors))->toBeNull();
});

it('replaces the active filter rather than combining two', function (): void {
    $filters = (new Filters(range: '7d', country: 'GB'))->with('route', 'pricing.index');

    expect($filters->route)->toBe('pricing.index')
        ->and($filters->country)->toBeNull()
        ->and($filters->active())->toBe(['route' => 'pricing.index'])
        ->and($filters->range)->toBe('7d');
});

/**
 * A hand-written URL naming two dimensions asks for an intersection that was
 * never rolled up. One is honoured, and the link the page writes back carries
 * only that one rather than propagating the ignored half.
 */
it('honours one dimension when a URL names two', function (): void {
    $filters = Filters::fromRequest(Request::create('/cairn?route=pricing.index&country=GB'));

    expect($filters->active())->toBe(['route' => 'pricing.index'])
        ->and($filters->dimension())->toBe('route')
        ->and($filters->toQuery())->not->toHaveKey('country');
});

it('charts a single day by hour and a year by month', function (): void {
    expect((new Filters(range: 'today'))->interval())->toBe(Period::Hour)
        ->and((new Filters(range: '30d'))->interval())->toBe(Period::Day)
        ->and((new Filters(range: '12m'))->interval())->toBe(Period::Month);
});

/**
 * Formatting an hourly bucket as a date prints today's date 24 times, which
 * tells the reader nothing about which hour is which.
 */
it('labels an hourly chart by hour rather than by date', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn?range=today')->assertOk()->getContent());

    // Seeded traffic all lands in the 09:00 bucket.
    expect($html)->toContain('09:00')
        ->and($html)->toContain('00:00')
        ->and($html)->not->toContain(CarbonImmutable::now('UTC')->toFormattedDateString());
});

/**
 * Visitors are counted per day, so an hourly bucket has none. Showing the
 * day's total against every hour would read as a real hourly measurement.
 */
it('shows no per-hour visitor count but keeps the day total', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn?range=today')->assertOk()->getContent());

    // The table says why the column is empty rather than leaving the reader to
    // interpret a row of em dashes. The headline figure is unaffected — that
    // covers the whole window, which today *is* a day; see ReportTest.
    expect($html)->toContain('visitors are counted per day');
});

it('gives every chart point a hover readout that needs no JavaScript', function (): void {
    seedTraffic();

    $html = asString(cairnTest()->get('/cairn?range=today')->assertOk()->getContent());

    preg_match('/<span class="chart-hit(?:(?!chart-hit).)*?09:00.*?<\/b> pageviews/s', $html, $readout);

    expect(strip_tags($readout[0] ?? ''))->toContain('5');
});

it('caps a filter value read from the URL', function (): void {
    $filters = Filters::fromRequest(
        Request::create('/cairn?route='.str_repeat('a', 5000))
    );

    expect(strlen($filters->route ?? ''))->toBe(255);
});

/*
|--------------------------------------------------------------------------
| Widgets
|--------------------------------------------------------------------------
*/

it('registers every shipped widget', function (): void {
    expect(app(WidgetRegistry::class)->all())->toHaveCount(20);
});

/**
 * Laravel's mergeConfigFrom merges top-level keys only, so a deployer who
 * published config/cairn.php before this key existed would otherwise get a
 * dashboard that renders successfully and shows nothing at all — with no
 * error to explain it. Found by upgrading a real application, not by the suite.
 */
it('falls back to the shipped widgets when config predates the key', function (): void {
    config()->set('cairn.dashboard', [
        'enabled' => true,
        'driver' => 'blade',
        'path' => 'cairn',
        'middleware' => ['web'],
        // No 'widgets' key, exactly as an older published config would have.
    ]);

    expect(app(WidgetRegistry::class)->all())->toHaveCount(20);

    cairnTest()->get('/cairn')->assertOk()->assertSee('Top routes');
});

/**
 * An explicitly empty list is somebody choosing to show nothing, which is
 * different from never having been asked.
 */
it('honours an explicitly empty widget list', function (): void {
    config()->set('cairn.dashboard.widgets', []);

    expect(app(WidgetRegistry::class)->all())->toBe([]);

    cairnTest()->get('/cairn')->assertOk()->assertDontSee('Top routes');
});

it('shows nothing rather than failing when the widget list is not an array at all', function (): void {
    config()->set('cairn.dashboard.widgets', 'nonsense');

    expect(app(WidgetRegistry::class)->all())->toBe([]);
});

it('resolves a widget by key', function (): void {
    expect(app(WidgetRegistry::class)->find('top-routes'))->toBeInstanceOf(TopRoutes::class)
        ->and(app(WidgetRegistry::class)->find('nope'))->toBeNull();
});

/**
 * A typo in config should cost one panel, not the page.
 */
it('skips a widget class that cannot be resolved', function (): void {
    config()->set('cairn.dashboard.widgets', [TopRoutes::class, 'Divoto\Cairn\NotAWidget']);

    expect(app(WidgetRegistry::class)->all())->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| Landing and exit pages
|--------------------------------------------------------------------------
|
| The first dimension measured from cairn_sessions rather than cairn_entries,
| and therefore the first one that can report a bounce rate per value. In
| 1.1.0 a session metric under any filter rendered as an em dash, because the
| session table carried no dimension columns to narrow by. For these two it
| does, and this section is where that reversal is pinned down.
|
*/

/**
 * Two visits begin on /pricing and one of them bounces; one begins on /docs
 * and bounces. Every expectation below is that hand count.
 */
function seedVisits(): void
{
    $today = CarbonImmutable::now('UTC')->startOfDay()->addHours(9);
    $connection = app(DatabaseManager::class)->connection(Tables::connection());

    foreach ([
        ['/pricing', '/checkout', 3, false, 180],
        ['/pricing', '/pricing', 1, true, 0],
        ['/docs', '/docs', 1, true, 0],
    ] as $index => [$entry, $exit, $pages, $bounce, $seconds]) {
        $at = $today->addMinutes($index);

        $connection->table(Tables::sessions())->insert([
            'id' => Binary::bind($connection, random_bytes(8)),
            'visitor' => Binary::bind($connection, random_bytes(16)),
            'started_at' => $at->toDateTimeString(),
            'last_activity_at' => $at->addSeconds($seconds)->toDateTimeString(),
            'page_count' => $pages,
            'duration_seconds' => $seconds,
            'entry_url' => $entry,
            'exit_url' => $exit,
            'is_bounce' => $bounce,
            'tenant_id' => '',
        ]);
    }

    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Day);
    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Hour);
}

it('renders the landing pages panel', function (): void {
    seedVisits();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Landing pages')
        ->assertSee('/pricing');
});

/**
 * The acceptance criterion for the block: a bounce rate per page that matches
 * a hand count of the session table. Two visits began on /pricing, one of them
 * bounced, and the average duration is 180 seconds over the two.
 */
it('reports a bounce rate per landing page', function (): void {
    seedVisits();

    $row = app(LandingPages::class)->rows(new Filters(range: 'today'))->first();

    expect($row?->dimension('entry_url'))->toBe('/pricing')
        ->and($row?->metric(Metric::Sessions))->toBe(2.0)
        ->and($row?->metric(Metric::BounceRate))->toBe(0.5)
        ->and($row?->metric(Metric::AvgSessionDuration))->toBe(90.0);
});

/**
 * The reversal. Under 1.1.0 every filter withheld sessions and bounce rate,
 * because the session table carried nothing to narrow by and a site-wide
 * figure wearing a filter's label is a lie. A landing page is a column on that
 * table, so this is the first filter that can honestly narrow them.
 */
it('narrows the headline sessions and bounce rate to a landing page', function (): void {
    seedVisits();

    $row = app(Overview::class)->rows(new Filters(range: 'today', entryPage: '/pricing'))->first();

    expect($row?->metric(Metric::Sessions))->toBe(2.0)
        ->and($row?->metric(Metric::BounceRate))->toBe(0.5);
});

/**
 * The other half of the same rule: a country filter still withholds them, and
 * for the same reason it always did. Nothing about this block widened that.
 */
it('still withholds sessions from a filter measured on entries', function (): void {
    seedTraffic();

    expect(app(Overview::class)->rows(new Filters(range: 'today', country: 'GB'))
        ->first()?->metric(Metric::Sessions))->toBeNull();
});

/**
 * A landing page rollup carries no events, conversions or vitals — those are
 * entry-derived and the session table never saw them. Asking for one under
 * this filter must withhold it rather than answer site-wide.
 */
it('withholds an entry-derived metric under a landing page filter', function (): void {
    seedVisits();

    expect(Metric::Events->isMeasuredFor(Dimension::EntryPage))->toBeFalse()
        ->and(Metric::AvgLcp->isMeasuredFor(Dimension::EntryPage))->toBeFalse()
        // Pageviews survives: the session row counts the pages in the visit.
        ->and(Metric::Pageviews->isMeasuredFor(Dimension::EntryPage))->toBeTrue();
});

it('links a landing page row to the filtered page', function (): void {
    seedVisits();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('entry_url=%2Fpricing', escape: false);
});

it('renders the exit pages panel when it is enabled', function (): void {
    seedVisits();

    config()->set('cairn.dashboard.widgets', [ExitPages::class]);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Exit pages')
        ->assertSee('/checkout');
});

/*
|--------------------------------------------------------------------------
| Core Web Vitals
|--------------------------------------------------------------------------
*/

/**
 * Seed traffic with measured vitals on one route and none on another, which is
 * what an installation actually looks like: the observers are Chromium-only
 * and the beacon is optional.
 */
function seedVitalsTraffic(): void
{
    $today = CarbonImmutable::now('UTC')->startOfDay()->addHours(9);

    foreach ([
        ['pricing.index', 1800, 90, 40],
        ['pricing.index', 4200, 350, 250],
        ['home.index', null, null, null],
    ] as $index => [$route, $lcp, $inp, $cls]) {
        /** @var Collection<int, Entry> $collection */
        $collection = new Collection([new Entry(
            occurredAt: $today->addMinutes($index),
            type: EntryType::Pageview,
            visitor: random_bytes(16),
            route: $route,
            url: '/'.$route,
            durationMs: 20,
            lcpMs: $lcp,
            inpMs: $inp,
            clsMilli: $cls,
        )]);

        app(Storage::class)->store($collection);
    }

    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Day);
    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Hour);
}

it('renders the web vitals panel', function (): void {
    seedVitalsTraffic();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Core Web Vitals')
        ->assertSee('pricing.index');
});

/**
 * The acceptance criterion for the block: one of the two measured page views
 * met every threshold, so each good share is exactly half — computed from the
 * stored good count over the stored sample count, not averaged from per-bucket
 * shares.
 */
it('reports the good share as a ratio of the counts that were stored', function (): void {
    seedVitalsTraffic();

    $row = app(WebVitals::class)->rows(new Filters(range: 'today'))->first();

    expect($row?->metric(Metric::LcpGoodRate))->toBe(0.5)
        ->and($row?->metric(Metric::InpGoodRate))->toBe(0.5)
        ->and($row?->metric(Metric::ClsGoodRate))->toBe(0.5)
        // 6000ms over two samples, 440ms over two, 290 thousandths over two.
        ->and($row?->metric(Metric::AvgLcp))->toBe(3000.0)
        ->and($row?->metric(Metric::AvgInp))->toBe(220.0)
        ->and($row?->metric(Metric::AvgCls))->toBe(145.0);
});

/**
 * A route nothing measured is left out rather than rendered as a row of em
 * dashes, which takes as much space as an answer while saying nothing.
 */
it('leaves out a route with no vitals samples', function (): void {
    seedVitalsTraffic();

    $routes = app(WebVitals::class)->rows(new Filters(range: 'today'))
        ->map(static fn (ReportRow $row): string => (string) $row->dimension('route'))
        ->values()
        ->all();

    expect($routes)->toContain('pricing.index');
    expect(in_array('home.index', $routes, true))->toBeFalse();
});

/**
 * Without the beacon nothing measures a vital at all. An empty panel has to
 * say that, rather than leaving a reader to conclude their pages are slow.
 */
it('tells the reader the vitals panel needs the beacon', function (): void {
    config()->set('cairn.dashboard.widgets', [WebVitals::class]);
    config()->set('cairn.recorders.'.ClientMetrics::class.'.enabled', false);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('This needs the optional JavaScript beacon, which is not enabled.');
});

/**
 * With the beacon on and nothing measured yet, "not enabled" is wrong and
 * sends the reader back to a layout that is already correct. The panel says
 * which of the two it is.
 */
it('tells the reader the beacon is on but has measured nothing in the period', function (): void {
    config()->set('cairn.dashboard.widgets', [WebVitals::class]);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('The optional JavaScript beacon is enabled, but no browser has reported a measurement in this period.')
        ->assertDontSee('which is not enabled');
});

/*
|--------------------------------------------------------------------------
| Slowest routes
|--------------------------------------------------------------------------
*/

/**
 * Three routes: a fast one and a slow one with enough traffic to rank, and a
 * rarely visited one whose single request was the slowest of all.
 */
function seedResponseTimes(): void
{
    $today = CarbonImmutable::now('UTC')->startOfDay()->addHours(9);

    $requests = [
        ...array_fill(0, 5, ['home.index', 40]),
        ...array_fill(0, 5, ['report.show', 900]),
        ['admin.export', 8000],
    ];

    foreach ($requests as $index => [$route, $duration]) {
        /** @var Collection<int, Entry> $collection */
        $collection = new Collection([new Entry(
            occurredAt: $today->addMinutes($index),
            type: EntryType::Pageview,
            visitor: random_bytes(16),
            route: $route,
            url: '/'.$route,
            durationMs: $duration,
        )]);

        app(Storage::class)->store($collection);
    }

    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Day);
    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Hour);
}

it('ranks routes by their average response time', function (): void {
    seedResponseTimes();

    $rows = app(SlowestRoutes::class)->rows(new Filters(range: 'today'));

    expect($rows)->toHaveCount(2)
        ->and(row($rows, 0)->dimension('route'))->toBe('report.show')
        ->and(row($rows, 0)->metric(Metric::AvgResponseTime))->toBe(900.0)
        ->and(row($rows, 0)->metric(Metric::Pageviews))->toBe(5.0)
        ->and(row($rows, 1)->dimension('route'))->toBe('home.index');
});

/**
 * One 8-second request is not a slow route, it is one slow request. Ranked,
 * it would sit above the route people are actually waiting on.
 */
it('does not rank a route with too few pageviews to average', function (): void {
    seedResponseTimes();

    $routes = app(SlowestRoutes::class)->rows(new Filters(range: 'today'))
        ->map(static fn (ReportRow $row): string => (string) $row->dimension('route'))
        ->all();

    expect(in_array('admin.export', $routes, true))->toBeFalse();
});

it('renders the slowest routes panel', function (): void {
    seedResponseTimes();

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Slowest routes')
        ->assertSee('report.show');
});

it('says nothing has been recorded when no route has enough traffic', function (): void {
    config()->set('cairn.dashboard.widgets', [SlowestRoutes::class]);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Slowest routes')
        ->assertSee('Nothing recorded in this period.');
});

/*
|--------------------------------------------------------------------------
| The opt-in panels
|--------------------------------------------------------------------------
|
| Languages and Screen sizes report two things Cairn recorded from 1.0 and
| never showed. Both ship as classes and stay out of the default widget list
| — fifteen panels is already a long page — so every test here enables them
| the way a deployer would.
|
*/

/**
 * Seed traffic carrying the client-side dimensions. Screen class arrives only
 * with the beacon, so one entry is left without it to stand for a pageview
 * recorded before the beacon reported.
 */
function seedClientTraffic(): void
{
    $today = CarbonImmutable::now('UTC')->startOfDay()->addHours(9);

    foreach ([
        ['en-GB', ScreenClass::Large],
        ['en-GB', ScreenClass::Large],
        ['de', ScreenClass::Small],
        ['fr', ScreenClass::Unknown],
    ] as $index => [$language, $screenClass]) {
        /** @var Collection<int, Entry> $collection */
        $collection = new Collection([new Entry(
            occurredAt: $today->addMinutes($index),
            type: EntryType::Pageview,
            visitor: random_bytes(16),
            route: 'pricing.index',
            url: '/pricing',
            screenClass: $screenClass,
            language: $language,
            durationMs: 20,
        )]);

        app(Storage::class)->store($collection);
    }

    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Day);
    app(Storage::class)->rollup($today->startOfDay(), $today->endOfDay(), Period::Hour);
}

it('renders the languages and screen sizes panels when they are enabled', function (): void {
    seedClientTraffic();

    config()->set('cairn.dashboard.widgets', [Languages::class, ScreenSizes::class]);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Languages')
        ->assertSee('Screen sizes')
        ->assertSee('en-GB')
        ->assertSee('Large (1024–1439px)', escape: false);
});

/**
 * A tag is shown as recorded. The recorder keeps the first tag of the header
 * and truncates it, so "en-GB" is what was measured and folding it into "en"
 * on the way out would report something nobody counted.
 */
it('shows a language tag as it was recorded', function (): void {
    seedClientTraffic();

    /** @var list<string> $tags */
    $tags = app(Languages::class)->rows(new Filters(range: 'today'))
        ->map(static fn (ReportRow $row): string => (string) $row->dimension('language'))
        ->values()
        ->all();

    expect($tags)->toContain('en-GB');
    expect(in_array('en', $tags, true))->toBeFalse();
});

/**
 * The unknown bucket is a fact about measurement, not about screens. On a
 * ranked table it reads as a size, and often as the largest one.
 */
it('drops the unknown bucket from the screen sizes panel', function (): void {
    seedClientTraffic();

    $rows = app(ScreenSizes::class)->rows(new Filters(range: 'today'));

    expect($rows->pluck('dimensions.screen_class')->all())
        ->not->toContain(ScreenClass::Unknown->value)
        ->and($rows)->toHaveCount(2);
});

/**
 * Without the beacon nothing measures a viewport at all, so the panel says so
 * rather than showing a zero — which would read as "everybody has an unknown
 * screen" instead of "nothing is being measured".
 */
it('tells the reader the screen sizes panel needs the beacon', function (): void {
    config()->set('cairn.dashboard.widgets', [ScreenSizes::class]);
    config()->set('cairn.recorders.'.ClientMetrics::class.'.enabled', false);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('This needs the optional JavaScript beacon, which is not enabled.');
});

/**
 * Both are clickable, which is only honest because both are rolled up: the
 * filter reaches the headline totals rather than narrowing one panel while
 * the rest of the page goes on answering site-wide.
 */
it('narrows the headline totals to a language and to a screen size', function (Filters $filters, float $expected): void {
    seedClientTraffic();

    expect(app(Overview::class)->rows($filters)->first()?->metric(Metric::Pageviews))
        ->toBe($expected);
})->with([
    // Of the four seeded pageviews: two in en-GB, two on a large screen.
    'language' => [fn (): Filters => new Filters(range: 'today', language: 'en-GB'), 2.0],
    'screen class' => [
        fn (): Filters => new Filters(range: 'today', screenClass: (string) ScreenClass::Large->value),
        2.0,
    ],
]);

it('links a language row to the filtered page', function (): void {
    seedClientTraffic();

    config()->set('cairn.dashboard.widgets', [Languages::class]);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('language=en-GB', escape: false);
});

it('renders with a reordered widget list', function (): void {
    config()->set('cairn.dashboard.widgets', [TopRoutes::class]);

    cairnTest()->get('/cairn')->assertOk()->assertSee('Top routes')->assertDontSee('Browsers');
});

/**
 * The acceptance criterion: a widget's rendered numbers match a direct call to
 * the report builder. If these ever diverge, the dashboard is showing
 * something the API would contradict.
 */
it('renders the same numbers the report builder returns', function (): void {
    seedTraffic();

    $filters = new Filters(range: 'today');
    $widget = app(TopRoutes::class);

    $fromWidget = $widget->rows($filters);

    [$from, $to] = $filters->window();

    $fromBuilder = Cairn::report()
        ->between($from, $to)
        ->interval($filters->interval())
        ->metrics(Metric::Pageviews)
        ->groupBy(Dimension::Route)
        ->orderByDesc(Metric::Pageviews)
        ->limit(10)
        ->get();

    expect($fromWidget->count())->toBe($fromBuilder->count())
        ->and(row($fromWidget)->dimension('route'))->toBe(row($fromBuilder)->dimension('route'))
        ->and(row($fromWidget)->metric(Metric::Pageviews))
        ->toBe(row($fromBuilder)->metric(Metric::Pageviews));
});

/**
 * One widget asking for something unavailable must not take the dashboard
 * down — the other fourteen are still worth showing.
 */
it('contains a failing widget to its own panel', function (): void {
    seedTraffic();

    config()->set('cairn.dashboard.widgets', [BrokenWidget::class, TopRoutes::class]);

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Top routes')
        ->assertSee('Nothing recorded in this period');
});

/*
|--------------------------------------------------------------------------
| The invariant
|--------------------------------------------------------------------------
*/

/**
 * Project rule: the dashboard never scans raw entries. This is what keeps it fast
 * as the raw table grows, and what makes the short retention window safe.
 */
it('issues no query against cairn_entries', function (): void {
    seedTraffic();

    $touched = [];

    app(DatabaseManager::class)->connection(Tables::connection())->listen(
        function (QueryExecuted $query) use (&$touched): void {
            if (str_contains($query->sql, Tables::entries())) {
                $touched[] = $query->sql;
            }
        }
    );

    cairnTest()->get('/cairn')->assertOk();

    expect($touched)->toBe([]);
});

it('shows live visitors from presence', function (): void {
    app(Presence::class)->touch(random_bytes(16), '/pricing');

    cairnTest()->get('/cairn')
        ->assertOk()
        ->assertSee('Right now')
        ->assertSee('visitor in the last 5 minutes');
});

/**
 * A live feed is a small dataset, and a small dataset with a rich record per
 * row is where individuals stop being anonymous.
 */
it('shows only a shortened hash and a page in the activity feed', function (): void {
    app(Presence::class)->touch(random_bytes(16), '/pricing');

    $html = asString(cairnTest()->get('/cairn')->assertOk()->getContent());

    expect($html)->toContain('Active pages')
        ->and($html)->toContain('identifies nobody');
});
