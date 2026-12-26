<?php

declare(strict_types=1);

namespace Divoto\Cairn\Support;

/**
 * The geometry of the overview chart.
 *
 * Computed on the server so the chart is in the HTML: it reads with scripting
 * disabled, and it prints. Everything is a percentage of the plot, with zero
 * at the top as SVG has it, so one set of numbers places both the drawing,
 * which stretches with the panel, and the labels over it, which must not.
 */
final class Chart
{
    /**
     * An axis that starts at zero and ends on a round number.
     *
     * The step is 1, 2 or 5 times a power of ten and never below one, because
     * these are counts and half a pageview is not a gridline.
     *
     * @return array{max: float, ticks: list<float>}
     */
    public static function axis(float $peak, int $lines = 4): array
    {
        $peak = max(1.0, $peak);
        $rough = $peak / max(1, $lines);
        $power = 10 ** floor(log10($rough));

        $step = $power * 10;

        foreach ([1, 2, 5] as $multiple) {
            if ($power * $multiple >= $rough) {
                $step = $power * $multiple;

                break;
            }
        }

        $step = max(1.0, (float) $step);
        $count = (int) ceil($peak / $step);

        return [
            'max' => $step * $count,
            'ticks' => array_map(static fn (int $i): float => $step * $i, range(0, $count)),
        ];
    }

    /**
     * Where a position sits across the plot.
     */
    public static function x(int $index, int $slots): float
    {
        return $slots < 2 ? 50.0 : round($index / ($slots - 1) * 100, 3);
    }

    /**
     * Where a value sits down the plot.
     */
    public static function y(float $value, float $max): float
    {
        return round(100 - $value / max(1.0, $max) * 100, 3);
    }

    /**
     * Split a series at its gaps, as runs of points.
     *
     * A null is a figure that does not exist, and a line drawn across it would
     * invent one.
     *
     * @param  list<float|null>  $values
     * @return list<list<array{float, float}>>
     */
    public static function runs(array $values, int $slots, float $max): array
    {
        $runs = [];
        $run = [];

        foreach ($values as $index => $value) {
            if ($value === null) {
                if ($run !== []) {
                    $runs[] = $run;
                }

                $run = [];

                continue;
            }

            $run[] = [self::x($index, $slots), self::y($value, $max)];
        }

        if ($run !== []) {
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * A smooth SVG path through every point.
     *
     * A monotone cubic: the curve never rises above the higher of two
     * neighbouring points or falls below the lower one. An ordinary spline
     * overshoots, and would draw a peak nobody measured or dip under zero.
     *
     * @param  list<array{float, float}>  $points
     */
    public static function path(array $points): string
    {
        $count = count($points);

        if ($count === 0) {
            return '';
        }

        $path = 'M'.$points[0][0].' '.$points[0][1];

        if ($count === 1) {
            return $path;
        }

        $slopes = [];

        for ($i = 0; $i < $count - 1; $i++) {
            $slopes[] = ($points[$i + 1][1] - $points[$i][1]) / ($points[$i + 1][0] - $points[$i][0]);
        }

        // The tangent at each point: flat at a turn, and otherwise the
        // harmonic mean of the slopes either side, which is what keeps the
        // curve between its neighbours.
        $tangents = [$slopes[0]];

        for ($i = 1; $i < $count - 1; $i++) {
            $before = $slopes[$i - 1];
            $after = $slopes[$i];

            $tangents[] = $before * $after <= 0 ? 0.0 : 2 * $before * $after / ($before + $after);
        }

        $tangents[] = $slopes[$count - 2];

        for ($i = 0; $i < $count - 1; $i++) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[$i + 1];
            $third = ($x2 - $x1) / 3;

            $path .= sprintf(
                ' C%s %s %s %s %s %s',
                round($x1 + $third, 3),
                round($y1 + $tangents[$i] * $third, 3),
                round($x2 - $third, 3),
                round($y2 - $tangents[$i + 1] * $third, 3),
                $x2,
                $y2,
            );
        }

        return $path;
    }

    /**
     * The same curve, closed along the baseline for filling.
     *
     * @param  list<array{float, float}>  $points
     */
    public static function area(array $points): string
    {
        if ($points === []) {
            return '';
        }

        return self::path($points)
            .' L'.$points[count($points) - 1][0].' 100'
            .' L'.$points[0][0].' 100 Z';
    }

    /**
     * Which positions to label along the axis, evenly spaced.
     *
     * @return list<int>
     */
    public static function labels(int $slots, int $most = 7): array
    {
        if ($slots < 1) {
            return [];
        }

        return range(0, $slots - 1, max(1, (int) ceil($slots / $most)));
    }
}
