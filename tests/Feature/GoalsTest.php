<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Divoto\Cairn\Contracts\Storage;
use Divoto\Cairn\Data\Entry;
use Divoto\Cairn\Data\ReportRow;
use Divoto\Cairn\Enums\EntryType;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Enums\Period;
use Divoto\Cairn\Support\Tables;
use Divoto\Cairn\Widgets\Filters;
use Divoto\Cairn\Widgets\Shipped\Goals;
use Divoto\Cairn\Widgets\WidgetRegistry;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Gate::define('viewCairn', fn (mixed $user = null): bool => true);
    cairnTest()->travelTo(CarbonImmutable::parse('2026-12-26 14:20:00', 'UTC'));
});

function reachGoals(int $sessions = 10): void
{
    $now = CarbonImmutable::now('UTC');

    /** @var Collection<int, Entry> $entries */
    $entries = new Collection;

    foreach ([
        [EntryType::Pageview, 'checkout.complete', null, 2],
        [EntryType::Pageview, 'home.index', null, 20],
        [EntryType::Event, 'home.index', 'signed_up', 3],
        [EntryType::Conversion, 'home.index', 'signed_up', 1],
        [EntryType::Event, 'home.index', 'shared', 7],
    ] as [$type, $route, $name, $times]) {
        for ($i = 0; $i < $times; $i++) {
            $entries->push(new Entry(occurredAt: $now, type: $type, visitor: random_bytes(16), name: $name, route: $route, url: '/'));
        }
    }

    app(Storage::class)->store($entries);
    app(Storage::class)->rollup($now, $now, Period::Hour);

    if ($sessions > 0) {
        app(DatabaseManager::class)->connection(Tables::connection())->table(Tables::aggregates())->insert([
            'bucket' => $now->startOfHour()->getTimestamp(), 'period' => 'hour', 'type' => 'sessions',
            'aggregate' => 'overall', 'key' => '[]', 'key_hash' => binaryColumn(substr(hash('sha256', '[]', true), 0, 16)),
            'value' => $sessions, 'tenant_id' => '',
        ]);
    }
}

it('labels each figure, for the phone layout that has no header row', function (): void {
    config()->set('cairn.goals', ['Signed up' => ['event' => 'signed_up']]);
    reachGoals();

    cairnTest()->get('/cairn')->assertOk()
        ->assertSee('class="stacked" style="--columns: 2"', false)
        ->assertSee('data-label="Conversion rate">40.0%', false);
});

it('counts a route reached and an event or conversion fired', function (): void {
    config()->set('cairn.goals', [
        'Signed up' => ['event' => 'signed_up'],
        'Checkout finished' => ['route' => 'checkout.complete'],
        'Never met' => ['event' => 'referred_a_friend'],
    ]);
    reachGoals();

    $rows = app(Goals::class)->rows(new Filters);

    expect($rows->map(fn (ReportRow $row): array => [
        $row->dimension('goal'), $row->metric(Metric::Conversions), $row->metric(Metric::ConversionRate),
    ])->all())->toBe([
        ['Signed up', 4.0, 0.4],
        ['Checkout finished', 2.0, 0.2],
        ['Never met', 0.0, 0.0],
    ]);
});

it('gives no rate where there were no sessions', function (): void {
    config()->set('cairn.goals', ['Signed up' => ['event' => 'signed_up']]);
    reachGoals(sessions: 0);

    expect(app(Goals::class)->rows(new Filters)->first()?->metric(Metric::ConversionRate))->toBeNull();
});

it('appears once there is a goal, and skips one that names nothing', function (): void {
    expect(app(WidgetRegistry::class)->find('goals'))->toBeNull();

    config()->set('cairn.goals', ['Empty' => [], 'Blank' => ['route' => ''], 'Wrong' => 'signed_up']);
    expect(app(WidgetRegistry::class)->find('goals'))->toBeNull();

    config()->set('cairn.goals', ['Signed up' => ['event' => 'signed_up'], 'Names nothing' => []]);
    expect(app(WidgetRegistry::class)->find('goals'))->toBeInstanceOf(Goals::class);

    reachGoals();
    cairnTest()->get('/cairn')->assertOk()->assertSee('Signed up')->assertSee('40.0%')->assertDontSee('Names nothing');
});

it('contains a failure to its own panel', function (): void {
    config()->set('cairn.goals', ['Signed up' => ['event' => 'signed_up']]);
    cairnStorageGone();

    expect(app(Goals::class)->rows(new Filters))->toBeEmpty();
});
