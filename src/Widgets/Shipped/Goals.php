<?php

declare(strict_types=1);

namespace Divoto\Cairn\Widgets\Shipped;

use Divoto\Cairn\Cairn;
use Divoto\Cairn\Data\ReportRow;
use Divoto\Cairn\Enums\Dimension;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Reporting\Report;
use Divoto\Cairn\Widgets\Filters;
use Divoto\Cairn\Widgets\Widget;
use Divoto\Cairn\Widgets\WidgetLayout;
use Divoto\Cairn\Widgets\WidgetSchema;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Collection;
use Throwable;

/**
 * How often each configured goal was reached.
 *
 * One step each, and nothing links one goal to another. That is the whole
 * feature: a sequence of steps would be a funnel, which Cairn does not do.
 *
 * The rate is the same quantity {@see Metric::ConversionRate} is everywhere
 * else, times reached over sessions, so the word means one thing on the page.
 * Sessions are also kept for as long as the goals' own counts are, where
 * visitor counts are pruned with the raw entries.
 */
final class Goals extends Widget
{
    public function __construct(
        Cairn $cairn,
        private readonly Config $config,
    ) {
        parent::__construct($cairn);
    }

    public function key(): string
    {
        return 'goals';
    }

    public function title(): string
    {
        return 'Goals';
    }

    public function description(): string
    {
        return 'Times each goal was reached, and that number as a share of sessions. Reaching a goal twice counts twice.';
    }

    public function isAvailable(): bool
    {
        return $this->goals() !== [];
    }

    /**
     * The sessions every rate is measured against.
     */
    public function query(Filters $filters): Report
    {
        return $this->report($filters)->metrics(Metric::Sessions);
    }

    public function schema(): WidgetSchema
    {
        return new WidgetSchema(
            layout: WidgetLayout::Table,
            dimension: 'goal',
            metrics: [Metric::Conversions, Metric::ConversionRate],
        );
    }

    /**
     * One row per goal in the order configured, including those never reached:
     * a goal nobody met is the row most worth seeing.
     *
     * @return Collection<int, ReportRow>
     */
    public function rows(Filters $filters): Collection
    {
        $goals = $this->goals();

        try {
            $reached = [
                'route' => $this->reached($filters, Dimension::Route, array_column($goals, 'route'), Metric::Pageviews),
                'event' => $this->reached($filters, Dimension::EventName, array_column($goals, 'event'), Metric::Events, Metric::Conversions),
            ];
            $sessions = $this->query($filters)->total()->metric(Metric::Sessions) ?? 0.0;
        } catch (Throwable $e) {
            report($e);

            return new Collection;
        }

        $rows = [];

        foreach ($goals as $name => $goal) {
            $count = isset($goal['route'])
                ? $reached['route'][$goal['route']] ?? 0.0
                : $reached['event'][$goal['event'] ?? ''] ?? 0.0;

            $metrics = [Metric::Conversions->value => $count];

            if ($sessions > 0.0) {
                $metrics[Metric::ConversionRate->value] = $count / $sessions;
            }

            $rows[] = new ReportRow(dimensions: ['goal' => (string) $name], metrics: $metrics);
        }

        return new Collection($rows);
    }

    /**
     * How often each of a dimension's values occurred.
     *
     * @param  list<string>  $values
     * @return array<string, float>
     */
    private function reached(Filters $filters, Dimension $dimension, array $values, Metric ...$metrics): array
    {
        if ($values === []) {
            return [];
        }

        $report = $this->report($filters)->groupBy($dimension)->metrics(...$metrics);

        foreach ($values as $value) {
            $report = $report->filter($dimension, $value);
        }

        $counts = [];

        foreach ($report->get() as $row) {
            $counts[(string) $row->dimension($dimension->value)] = array_sum($row->metrics);
        }

        return $counts;
    }

    /**
     * The configured goals, less any that name neither a route nor an event.
     *
     * @return array<array-key, array{route: string}|array{event: string}>
     */
    private function goals(): array
    {
        $configured = $this->config->get('cairn.goals');
        $goals = [];

        foreach (is_array($configured) ? $configured : [] as $name => $goal) {
            foreach (['route', 'event'] as $kind) {
                $value = is_array($goal) ? ($goal[$kind] ?? null) : null;

                if (is_string($value) && $value !== '') {
                    $goals[$name] = $kind === 'route' ? ['route' => $value] : ['event' => $value];

                    break;
                }
            }
        }

        return $goals;
    }
}
