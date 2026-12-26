<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Divoto\Cairn\Contracts\Storage;
use Divoto\Cairn\Contracts\UniqueCounter;
use Divoto\Cairn\Data\Entry;
use Divoto\Cairn\Enums\EntryType;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Enums\Period;
use Divoto\Cairn\Facades\Cairn;
use Divoto\Cairn\Integrations\Livewire\Dashboard as LivewireDashboard;
use Divoto\Cairn\Widgets\Filters;
use Divoto\Cairn\Widgets\Shipped\Overview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Gate::define('viewCairn', fn (mixed $user = null): bool => true);
    cairnTest()->travelTo(CarbonImmutable::parse('2026-12-26 14:20:00', 'UTC'));
});

function datesFrom(string $query): Filters
{
    return Filters::fromRequest(Request::create('/cairn?'.$query));
}

/**
 * Record pageviews on a day and roll it up, with or without the visitors.
 */
function trafficOn(string $day, int $pageviews, int $visitors, int $hour = 9): void
{
    $at = CarbonImmutable::parse($day, 'UTC')->addHours($hour);

    /** @var Collection<int, Entry> $entries */
    $entries = Collection::times($pageviews, static fn (): Entry => new Entry(
        occurredAt: $at,
        type: EntryType::Pageview,
        visitor: random_bytes(16),
        route: 'home.index',
        url: '/',
    ));

    app(Storage::class)->store($entries);

    for ($i = 0; $i < $visitors; $i++) {
        app(UniqueCounter::class)->add($day, 'overall', random_bytes(16));
    }

    foreach ([Period::Hour, Period::Day, Period::Month] as $period) {
        app(Storage::class)->rollup($at->startOfDay(), $at->endOfDay(), $period);
    }
}

it('reads a window of dates, whole days at both ends', function (): void {
    $filters = datesFrom('from=2026-12-01&to=2026-12-14');
    [$from, $to] = $filters->window();

    expect($filters->isCustom())->toBeTrue()
        ->and($from->toDateTimeString())->toBe('2026-12-01 00:00:00')
        ->and($to->toDateTimeString())->toBe('2026-12-14 23:59:59')
        ->and($filters->interval())->toBe(Period::Day)
        ->and($filters->rangeLabel())->toBe('Dec 1, 2026 – Dec 14, 2026');
});

it('charts a single day by the hour', function (string $query): void {
    $filters = datesFrom($query);

    expect($filters->interval())->toBe(Period::Hour)
        ->and($filters->rangeLabel())->toBe('Dec 3, 2026');
})->with(['from=2026-12-03&to=2026-12-03', 'from=2026-12-03', 'from=2026-12-03&to=', 'to=2026-12-03']);

it('settles on the window a person evidently meant', function (string $query, string $from, string $to): void {
    [$start, $end] = datesFrom($query)->window();

    expect($start->format('Y-m-d'))->toBe($from)->and($end->format('Y-m-d'))->toBe($to);
})->with([
    'the wrong way round' => ['from=2026-12-14&to=2026-12-01', '2026-12-01', '2026-12-14'],
    'ending in the future' => ['from=2026-12-20&to=2027-02-01', '2026-12-20', '2026-12-26'],
    'wholly in the future' => ['from=2027-01-05&to=2027-02-01', '2026-12-26', '2026-12-26'],
    'longer than a year' => ['from=2020-01-01&to=2026-12-26', '2025-12-26', '2026-12-26'],
]);

it('falls back to the range for a date it cannot read', function (string $query): void {
    expect(datesFrom($query)->isCustom())->toBeFalse()
        ->and(datesFrom($query)->range)->toBe('7d');
})->with(['range=7d&from=yesterday', 'range=7d&from=2026-02-31', 'range=7d&from[]=2026-12-01', 'range=7d&from=']);

it('writes a window as a range or as dates, never both', function (): void {
    $custom = datesFrom('from=2026-12-01&to=2026-12-14&country=GB');

    expect($custom->toQuery())->toBe(['from' => '2026-12-01', 'to' => '2026-12-14', 'compare' => 'previous_period', 'country' => 'GB'])
        ->and($custom->toQuery(['range' => '7d']))->toHaveKey('range')
        ->and($custom->toQuery(['range' => '7d']))->not->toHaveKey('from')
        ->and(datesFrom('range=7d')->toQuery(['from' => '2026-12-01', 'to' => '2026-12-02']))->not->toHaveKey('range')
        ->and($custom->with('route', 'home.index')->isCustom())->toBeTrue();
});

it('steps by the length of the window and stops at today', function (): void {
    expect(datesFrom('range=today')->shifted(-1))->toBe(['from' => '2026-12-25', 'to' => '2026-12-25'])
        ->and(datesFrom('range=today')->shifted(1))->toBeNull()
        ->and(datesFrom('from=2026-12-08&to=2026-12-14')->shifted(-1))->toBe(['from' => '2026-12-01', 'to' => '2026-12-07'])
        ->and(datesFrom('from=2026-12-16&to=2026-12-22')->shifted(1))->toBe(['from' => '2026-12-23', 'to' => '2026-12-26']);
});

it('shows only what happened inside the dates', function (): void {
    trafficOn('2026-12-02', 3, 2);
    trafficOn('2026-12-05', 4, 1);
    trafficOn('2026-12-06', 50, 9);

    $row = app(Overview::class)->rows(datesFrom('from=2026-12-02&to=2026-12-05'))->first();

    expect($row?->metric(Metric::Pageviews))->toBe(7.0)
        ->and($row?->metric(Metric::Visitors))->toBe(3.0);
});

it('offers the dates as a form that keeps the rest of the view', function (): void {
    $html = asString(cairnTest()->get('/cairn?from=2026-12-01&to=2026-12-14&country=GB&compare=none')->assertOk()->getContent());

    expect($html)->toContain('name="from" value="2026-12-01"')
        ->and($html)->toContain('name="to" value="2026-12-14"')
        ->and($html)->toContain('type="hidden" name="country" value="GB"')
        ->and($html)->toContain('type="hidden" name="compare" value="none"')
        ->and($html)->not->toContain('type="hidden" name="range"');
});

it('opens a day from the chart and from the table', function (): void {
    trafficOn('2026-12-05', 4, 1);

    $html = asString(cairnTest()->get('/cairn?from=2026-12-01&to=2026-12-14')->assertOk()->getContent());

    expect(substr_count($html, 'from=2026-12-05&amp;to=2026-12-05'))->toBe(2);
});

it('does not draw the hours that have not happened', function (): void {
    trafficOn('2026-12-26', 5, 2);

    $html = asString(cairnTest()->get('/cairn?range=today')->assertOk()->getContent());

    // 00:00 to 14:00, on an axis that still covers the whole day.
    expect(substr_count($html, 'class="chart-hit'))->toBe(15)
        ->and($html)->toContain('20:00');
});

it('takes the same dates in Livewire', function (): void {
    trafficOn('2026-12-05', 4, 1);

    Livewire::withQueryParams(['from' => '2026-12-05', 'to' => '2026-12-05'])
        ->test(LivewireDashboard::class)
        ->assertSee('Dec 5, 2026')
        ->assertSee('09:00');
});

/*
|--------------------------------------------------------------------------
| The JSON API
|--------------------------------------------------------------------------
*/

it('answers for a window of dates', function (): void {
    trafficOn('2026-12-05', 4, 1);
    config()->set('cairn.api.enabled', true);

    cairnTest()->getJson('/cairn/api/report?from=2026-12-05&to=2026-12-06')
        ->assertOk()
        ->assertJsonPath('data.0.attributes.metrics.pageviews', 4)
        ->assertJsonPath('meta.interval', 'day');
});

it('refuses a window it would have to adjust', function (string $query, string $parameter): void {
    config()->set('cairn.api.enabled', true);

    cairnTest()->getJson('/cairn/api/report?'.$query)
        ->assertStatus(422)
        ->assertJsonPath('errors.0.source.parameter', $parameter);
})->with([
    'not a date' => ['from=yesterday', 'from'],
    'a day that does not exist' => ['from=2026-02-31', 'from'],
    'an end without a start' => ['to=2026-12-01', 'to'],
    'the wrong way round' => ['from=2026-12-14&to=2026-12-01', 'from'],
    'the future' => ['from=2026-12-20&to=2027-01-20', 'to'],
    'too long' => ['from=2024-01-01&to=2026-01-01', 'from'],
    'a range as well' => ['range=7d&from=2026-12-01', 'range'],
]);

/*
|--------------------------------------------------------------------------
| Beyond the visitor counts
|--------------------------------------------------------------------------
|
| Visitor counts are pruned with the raw entries and pageviews are not. What
| is left of the counts is not the period's visitors, and must not be shown
| as if it were.
|
*/

it('withholds visitors for a day whose counts were pruned', function (): void {
    trafficOn('2026-10-05', 6, 0);

    $filters = datesFrom('from=2026-10-05&to=2026-10-05');
    $row = app(Overview::class)->rows($filters)->first();

    expect($row?->metric(Metric::Pageviews))->toBe(6.0)
        ->and($row?->metric(Metric::Visitors))->toBeNull();

    cairnTest()->get('/cairn?from=2026-10-05&to=2026-10-05')->assertSee('Visitors are blank because');
});

it('withholds a total that would count only the days that are left', function (): void {
    trafficOn('2026-10-05', 6, 0);
    trafficOn('2026-12-20', 4, 3);

    foreach (['90d', '12m'] as $range) {
        expect(app(Overview::class)->rows(new Filters(range: $range))->first()?->metric(Metric::Visitors))->toBeNull();
    }

    $series = app(Overview::class)->series(new Filters(range: '90d'));
    $on = fn (string $day): ?float => $series->first(fn ($row): bool => $row->bucket?->format('Y-m-d') === $day)?->metric(Metric::Visitors);

    expect($on('2026-10-05'))->toBeNull()
        ->and($on('2026-12-20'))->toBe(3.0);
});

it('still counts visitors where nothing was lost', function (): void {
    // A quiet stretch before the boundary, and an old day prune has not reached.
    trafficOn('2026-10-05', 6, 2);
    trafficOn('2026-12-20', 4, 3);

    expect(app(Overview::class)->rows(new Filters(range: '90d'))->first()?->metric(Metric::Visitors))->toBe(5.0);
});

it('makes no comparison against a period that lost its counts', function (): void {
    trafficOn('2026-11-10', 6, 0);
    trafficOn('2026-12-20', 4, 3);

    $row = app(Overview::class)->rows(new Filters(range: '30d'))->first();

    expect($row?->metric(Metric::Visitors))->toBe(3.0)
        ->and($row?->change(Metric::Visitors))->toBeNull()
        ->and($row?->change(Metric::Pageviews))->not->toBeNull();
});

it('withholds nothing when the counts are kept for good', function (): void {
    config()->set('cairn.retention.entries');
    trafficOn('2026-10-05', 6, 0);

    expect(Cairn::report()
        ->between(CarbonImmutable::parse('2026-10-05', 'UTC'), CarbonImmutable::parse('2026-10-05', 'UTC')->endOfDay())
        ->metrics(Metric::Visitors)->total()->metric(Metric::Visitors))->toBe(0.0);
});
