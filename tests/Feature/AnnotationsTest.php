<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Divoto\Cairn\Annotations\Annotations;
use Divoto\Cairn\Contracts\TenantResolver;
use Divoto\Cairn\Data\Annotation;
use Divoto\Cairn\Facades\Cairn;
use Divoto\Cairn\Integrations\Inertia\DashboardController as InertiaDashboard;
use Divoto\Cairn\Widgets\Filters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Gate::define('viewCairn', fn (mixed $user = null): bool => true);
    cairnTest()->travelTo(CarbonImmutable::parse('2026-12-26 14:20:00', 'UTC'));
});

/**
 * @return list<string>
 */
function labelsBetween(string $from, string $to): array
{
    return array_map(
        static fn (Annotation $annotation): string => $annotation->label,
        Cairn::annotations(CarbonImmutable::parse($from, 'UTC'), CarbonImmutable::parse($to, 'UTC')),
    );
}

it('marks now by default, or whenever it is told', function (): void {
    Cairn::annotate('Deployed v3');
    Cairn::annotate('Newsletter', CarbonImmutable::parse('2026-12-20 11:00', 'Europe/Sofia'));

    $annotations = Cairn::annotations(CarbonImmutable::parse('2026-12-20', 'UTC'), CarbonImmutable::now('UTC'));

    expect(array_map(fn (Annotation $a): array => [$a->label, $a->at->toDateTimeString()], $annotations))->toBe([
        ['Newsletter', '2026-12-20 09:00:00'],
        ['Deployed v3', '2026-12-26 14:20:00'],
    ]);
});

it('reads a window inclusive at both ends', function (): void {
    foreach (['2026-12-01 00:00:00', '2026-12-02 23:59:59', '2026-12-03 00:00:00'] as $at) {
        Cairn::annotate($at, CarbonImmutable::parse($at, 'UTC'));
    }

    expect(labelsBetween('2026-12-01 00:00:00', '2026-12-02 23:59:59'))->toHaveCount(2);
});

it('draws the mark, names it, and escapes it', function (): void {
    Cairn::annotate('Deployed <b>v3</b>', CarbonImmutable::parse('2026-12-20 09:30', 'UTC'));

    $html = asString(cairnTest()->get('/cairn?range=30d')->assertOk()->getContent());

    expect(substr_count($html, 'class="chart-mark"'))->toBe(1)
        ->and($html)->toContain('Dec 20, 09:30')
        ->and($html)->toContain('Deployed &lt;b&gt;v3&lt;/b&gt;')
        ->and($html)->not->toContain('Deployed <b>');

    expect(asString(cairnTest()->get('/cairn?range=today')->getContent()))->not->toContain('class="chart-mark"');
});

it('passes them to the Inertia page', function (): void {
    Cairn::annotate('Deployed v3');

    expect(app(InertiaDashboard::class)->props(new Filters)['annotations'])->toBeArray()->toHaveCount(1);
});

it('never lets a failure reach the caller', function (): void {
    Cairn::annotate('   ');
    expect(labelsBetween('2026-01-01', '2026-12-31'))->toBe([]);

    cairnStorageGone();
    Cairn::annotate('Deployed v3');

    expect(labelsBetween('2026-01-01', '2026-12-31'))->toBe([]);
    cairnTest()->get('/cairn')->assertOk();
});

it('shows one made outside any tenant to all, and a tenant its own', function (): void {
    $as = function (?string $tenant): Annotations {
        app()->instance(TenantResolver::class, new class($tenant) implements TenantResolver
        {
            public function __construct(private readonly ?string $tenant) {}

            public function resolve(): ?string
            {
                return $this->tenant;
            }
        });

        return app()->make(Annotations::class);
    };

    $as(null)->add('Deployed');
    $as('acme')->add('Acme sale');

    $seen = fn (?string $tenant): array => array_map(fn (Annotation $a): string => $a->label, $as($tenant)->latest());

    expect($seen('acme'))->toBe(['Acme sale', 'Deployed'])
        ->and($seen('globex'))->toBe(['Deployed'])
        ->and($seen(null))->toBe(['Deployed']);
});

it('annotates, lists and deletes from the command line', function (): void {
    expect(Artisan::call('cairn:annotate', ['--list' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('no annotations yet')
        ->and(Artisan::call('cairn:annotate', ['label' => 'Deployed v3', '--at' => '2026-12-20 09:30']))->toBe(0)
        ->and(Artisan::output())->toContain('2026-12-20 09:30 UTC: Deployed v3')
        ->and(Artisan::call('cairn:annotate', ['--list' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Deployed v3');

    $id = app(Annotations::class)->latest()[0]->id;

    expect(Artisan::call('cairn:annotate', ['--delete' => (string) $id]))->toBe(0)
        ->and(app(Annotations::class)->latest())->toBe([]);
});

it('fails with a reason when the command cannot do it', function (array $arguments, string $reason): void {
    expect(Artisan::call('cairn:annotate', $arguments))->toBe(1)
        ->and(Artisan::output())->toContain($reason);
})->with([
    'no label' => [[], 'Say what happened'],
    'an unreadable date' => [['label' => 'x', '--at' => 'not a date'], 'Could not read'],
    'an unknown id' => [['--delete' => '999'], 'no annotation with that id'],
]);
