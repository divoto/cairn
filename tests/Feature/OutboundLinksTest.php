<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Divoto\Cairn\Contracts\Storage;
use Divoto\Cairn\Enums\Dimension;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Enums\Period;
use Divoto\Cairn\Facades\Cairn;
use Divoto\Cairn\Recorders\ClientMetrics;
use Divoto\Cairn\Recorders\OutboundLinks;
use Divoto\Cairn\Support\Beacon;
use Divoto\Cairn\Support\Tables;
use Divoto\Cairn\Widgets\WidgetRegistry;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Route::middleware('web')->get('/links', fn (): string => 'ok')->name('links.index');
    Gate::define('viewCairn', fn (mixed $user = null): bool => true);
    config()->set('cairn.recorders.'.OutboundLinks::class.'.enabled', true);
});

function outboundEntries(): Builder
{
    return app(DatabaseManager::class)->connection(Tables::connection())
        ->table(Tables::entries())->where('type', 'outbound');
}

const OUTBOUND_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36';

function viewLinks(string $uri = '/links'): void
{
    cairnTest()->withHeaders(['User-Agent' => OUTBOUND_AGENT])->get($uri)->assertOk();
}

/**
 * @param  array<string, string>  $headers
 */
function clickTo(mixed $host, string $url = '/links', array $headers = []): void
{
    cairnTest()->withHeaders(['User-Agent' => OUTBOUND_AGENT, ...$headers])
        ->postJson('/cairn/collect', ['url' => $url, 'outbound' => $host])
        ->assertNoContent();
}

it('records the host a click led to, and nothing about the visit', function (): void {
    viewLinks();
    clickTo('Example.com');

    $row = (array) outboundEntries()->sole();

    expect($row['name'])->toBe('example.com')
        ->and($row['url'])->toBe('/links')
        ->and($row['session'])->toBeNull()
        ->and($row['referrer_host'])->toBeNull()
        ->and($row['route'])->toBeNull();
});

it('is off until it is switched on', function (): void {
    config()->set('cairn.recorders.'.OutboundLinks::class.'.enabled', false);
    viewLinks();
    clickTo('example.com');

    expect(outboundEntries()->count())->toBe(0)
        ->and(Beacon::tag())->not->toContain('outbound')
        ->and(app(WidgetRegistry::class)->find('outbound-links'))->toBeNull()
        ->and((require __DIR__.'/../../config/cairn.php')['recorders'][OutboundLinks::class]['enabled'])->toBeFalse();
});

it('refuses anything that is not the name of another site', function (mixed $host): void {
    viewLinks();
    clickTo($host);

    expect(outboundEntries()->count())->toBe(0);
})->with([
    'a whole URL' => ['https://example.com/reset?token=abc'],
    'a path after the host' => ['example.com/jane-doe'],
    'an IPv4 address' => ['203.0.113.7'],
    'an IPv6 address' => ['[2001:db8::1]'],
    'an email address' => ['jane@example.com'],
    'markup' => ['<script>.com'],
    'a bare word' => ['intranet'],
    'this site' => ['localhost'],
    'too long' => [str_repeat('a.', 120).'com'],
    'a list' => [['example.com']],
    'nothing' => [''],
]);

it('needs a pageview the server recorded', function (): void {
    clickTo('example.com');
    viewLinks();
    clickTo('example.com', '/elsewhere');

    expect(outboundEntries()->count())->toBe(0);
});

it('matches a page that was reached through a campaign link', function (): void {
    viewLinks('/links?utm_source=newsletter');
    clickTo('example.com');

    expect(outboundEntries()->count())->toBe(1);
});

it('honours a refusal to be measured', function (array $headers): void {
    viewLinks();
    clickTo('example.com', headers: $headers);

    expect(outboundEntries()->count())->toBe(0);
})->with([[['DNT' => '1']], [['Sec-GPC' => '1']], [['Sec-Fetch-Site' => 'cross-site']]]);

it('counts clicks by host without touching any other panel', function (): void {
    viewLinks();
    clickTo('example.com');
    clickTo('example.com');
    clickTo('laravel.com');

    $now = CarbonImmutable::now('UTC');
    app(Storage::class)->rollup($now->startOfDay(), $now->endOfDay(), Period::Day);

    $report = fn () => Cairn::report()->lastDays(1);
    $hosts = $report()->groupBy(Dimension::OutboundHost)->metrics(Metric::OutboundClicks)->orderByDesc(Metric::OutboundClicks)->get();
    $totals = $report()->metrics(Metric::OutboundClicks, Metric::Pageviews, Metric::Events)->total();

    expect($hosts->map(fn ($row): array => [$row->dimension('outbound_host'), $row->metric(Metric::OutboundClicks)])->all())
        ->toBe([['example.com', 2.0], ['laravel.com', 1.0]])
        ->and($totals->metric(Metric::OutboundClicks))->toBe(3.0)
        ->and($totals->metric(Metric::Pageviews))->toBe(1.0)
        ->and($totals->metric(Metric::Events))->toBe(0.0)
        ->and($report()->groupBy(Dimension::EventName)->metrics(Metric::Events)->get())->toBeEmpty();
});

it('shows the panel once it is switched on', function (): void {
    cairnTest()->get('/cairn')->assertOk()->assertSee('Outbound links');
});

it('sends each part of the script only when it is wanted', function (): void {
    $measures = 'cairn.recorders.'.ClientMetrics::class.'.enabled';

    expect(Beacon::tag())->toContain('outbound')->toContain('seconds');
    $both = Beacon::cspHash();

    config()->set($measures, false);
    expect(Beacon::tag())->toContain('outbound')
        ->and(Beacon::tag())->not->toContain('seconds')
        ->and(Beacon::cspHash())->not->toBe($both);

    // Off means off for the endpoint too, not only for the script.
    viewLinks();
    cairnTest()->withHeaders(['User-Agent' => OUTBOUND_AGENT])->postJson('/cairn/collect', ['url' => '/links', 'seconds' => 9]);

    expect(app(DatabaseManager::class)->connection(Tables::connection())
        ->table(Tables::entries())->whereNotNull('time_on_page')->count())->toBe(0);
});

it('keeps the outbound script small and free of the full address', function (): void {
    $minified = (string) file_get_contents(__DIR__.'/../../resources/dist/cairn-outbound.min.js');

    expect(strlen($minified))->toBeGreaterThan(0)->toBeLessThan(1024)
        ->and($minified)->toContain('hostname')
        ->and($minified)->not->toContain('.href')
        ->and($minified)->not->toContain('.search');
});
