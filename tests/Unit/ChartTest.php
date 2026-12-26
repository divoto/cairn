<?php

declare(strict_types=1);

use Divoto\Cairn\Support\Chart;

it('ends the axis on a round number at or above the peak', function (float $peak, float $max, int $ticks): void {
    $axis = Chart::axis($peak);

    expect($axis['max'])->toBe($max)
        ->and($axis['ticks'])->toHaveCount($ticks)
        ->and($axis['ticks'][0])->toBe(0.0);
})->with([
    'nothing recorded' => [0.0, 1.0, 2],
    'never half a pageview' => [2.0, 2.0, 3],
    'small' => [17.0, 20.0, 5],
    'hundreds' => [417.0, 600.0, 4],
    'thousands' => [7300.0, 8000.0, 5],
]);

it('places points across and down the plot', function (): void {
    expect(Chart::x(0, 5))->toBe(0.0)
        ->and(Chart::x(4, 5))->toBe(100.0)
        ->and(Chart::x(0, 1))->toBe(50.0)
        ->and(Chart::y(0.0, 20.0))->toBe(100.0)
        ->and(Chart::y(20.0, 20.0))->toBe(0.0);
});

it('breaks the line where there is no figure', function (): void {
    $runs = Chart::runs([null, 1.0, 2.0, null, 3.0], 5, 4.0);

    expect($runs)->toHaveCount(2)
        ->and($runs[0])->toHaveCount(2)
        ->and($runs[1])->toBe([[100.0, 25.0]]);
});

/**
 * An overshooting spline would draw a peak nobody measured, or dip below zero.
 * A cubic stays inside its control points, so those are what is checked.
 */
it('never curves past the points it joins', function (): void {
    $points = Chart::runs([0.0, 0.0, 90.0, 100.0, 3.0, 0.0, 40.0], 7, 100.0)[0];

    preg_match_all('/C(\S+) (\S+) (\S+) (\S+) (\S+) (\S+)/', Chart::path($points), $curves, PREG_SET_ORDER);

    expect($curves)->toHaveCount(6);

    foreach ($curves as $i => $curve) {
        $low = min($points[$i][1], $points[$i + 1][1]) - 0.01;
        $high = max($points[$i][1], $points[$i + 1][1]) + 0.01;

        expect((float) $curve[2])->toBeBetween($low, $high)
            ->and((float) $curve[4])->toBeBetween($low, $high);
    }
});

it('draws nothing for nothing and a move for one point', function (): void {
    expect(Chart::path([]))->toBe('')
        ->and(Chart::area([]))->toBe('')
        ->and(Chart::path([[50.0, 20.0]]))->toBe('M50 20')
        ->and(Chart::area([[0.0, 20.0], [100.0, 20.0]]))->toEndWith('L100 100 L0 100 Z');
});

it('labels a handful of positions however long the axis', function (): void {
    expect(Chart::labels(0))->toBe([])
        ->and(Chart::labels(1))->toBe([0])
        ->and(Chart::labels(24))->toBe([0, 4, 8, 12, 16, 20])
        ->and(count(Chart::labels(366)))->toBeLessThanOrEqual(7);
});
