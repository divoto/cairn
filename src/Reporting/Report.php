<?php

declare(strict_types=1);

namespace Divoto\Cairn\Reporting;

use BackedEnum;
use Carbon\CarbonImmutable;
use Divoto\Cairn\Contracts\Presence;
use Divoto\Cairn\Contracts\Storage;
use Divoto\Cairn\Contracts\TenantResolver;
use Divoto\Cairn\Contracts\UniqueCounter;
use Divoto\Cairn\Data\AggregateQuery;
use Divoto\Cairn\Data\ReportRow;
use Divoto\Cairn\Enums\Comparison;
use Divoto\Cairn\Enums\Dimension;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Enums\Period;
use Divoto\Cairn\Exceptions\UnavailableDimensionException;
use Divoto\Cairn\Support\Buckets;
use Divoto\Cairn\Support\CountsUniquesInBulk;
use Illuminate\Support\Collection;

/**
 * The one query layer.
 *
 * Blade, Livewire, Inertia, the JSON API, the Pulse cards and CSV export all
 * come through here. None of them writes a query of its own — which is what
 * keeps the numbers on the dashboard and the numbers in the API identical by
 * construction rather than by review.
 *
 * Three rules hold everything together:
 *
 * 1. **Only `cairn_aggregates` is read.** A request for something that was
 *    never rolled up throws, naming the combination. Silently scanning raw
 *    entries would turn a fast dashboard into a table scan nobody notices
 *    until the table is large.
 * 2. **Derived metrics are recomputed from their components at the level they
 *    are displayed at.** A week's bounce rate is that week's bounces over that
 *    week's sessions — never the mean of seven daily rates, which is a
 *    different and wrong number.
 * 3. **Tenancy is applied here, not by callers.** Isolation that depends on
 *    every call site remembering is not isolation.
 */
final class Report
{
    private CarbonImmutable $from;

    private CarbonImmutable $to;

    /** @var list<Metric> */
    private array $metrics = [Metric::Pageviews];

    /** @var list<Dimension> */
    private array $groupBy = [];

    /** @var array<string, list<string>> */
    private array $filters = [];

    private Comparison $comparison = Comparison::None;

    private Period $interval = Period::Day;

    private ?Metric $orderBy = null;

    private bool $descending = true;

    private ?int $limit = null;

    /** @var array<string, float> */
    private array $minimums = [];

    /**
     * @param  CarbonImmutable|null  $visitorsSince  The first day whose visitor counts retention still keeps, or null if it keeps them all.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly UniqueCounter $uniques,
        private readonly Presence $presence,
        private readonly TenantResolver $tenants,
        private readonly ?CarbonImmutable $visitorsSince = null,
    ) {
        $this->to = CarbonImmutable::now('UTC')->endOfDay();
        $this->from = $this->to->subDays(29)->startOfDay();
    }

    /**
     * Bound the report. Both ends are inclusive.
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): self
    {
        $this->from = $from->setTimezone('UTC');
        $this->to = $to->setTimezone('UTC');

        return $this;
    }

    /**
     * Shorthand for the last N whole days, ending today.
     */
    public function lastDays(int $days): self
    {
        $to = CarbonImmutable::now('UTC')->endOfDay();

        return $this->between($to->subDays(max(1, $days) - 1)->startOfDay(), $to);
    }

    public function metrics(Metric ...$metrics): self
    {
        $this->metrics = array_values($metrics);

        return $this;
    }

    public function groupBy(Dimension ...$dimensions): self
    {
        $this->groupBy = array_values($dimensions);

        return $this;
    }

    /**
     * Restrict the report to rows matching a dimension value.
     */
    public function filter(Dimension $dimension, string|int|BackedEnum $value): self
    {
        $resolved = $value instanceof BackedEnum ? (string) $value->value : (string) $value;

        $this->filters[$dimension->value] ??= [];
        $this->filters[$dimension->value][] = $resolved;

        return $this;
    }

    public function compare(Comparison $comparison): self
    {
        $this->comparison = $comparison;

        return $this;
    }

    public function interval(Period $period): self
    {
        $this->interval = $period;

        return $this;
    }

    public function orderByDesc(Metric $metric): self
    {
        $this->orderBy = $metric;
        $this->descending = true;

        return $this;
    }

    public function orderBy(Metric $metric): self
    {
        $this->orderBy = $metric;
        $this->descending = false;

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = max(1, $limit);

        return $this;
    }

    /**
     * Leave out rows where a metric falls below a floor.
     *
     * Applied before ordering and the limit, so a ranked table still fills to
     * its limit from the rows that qualify. Filtering afterwards would quietly
     * shrink it. A row with no figure for the metric is left out too, so the
     * metric has to be one the report asks for.
     *
     * Exists for averages, which rank badly on small samples: one slow request
     * to a route visited once puts that route at the top of "slowest routes",
     * above the route everyone is actually waiting on.
     */
    public function minimum(Metric $metric, float $value): self
    {
        $this->minimums[$metric->value] = $value;

        return $this;
    }

    /**
     * The report, one row per dimension value.
     *
     * With no grouping this is a single row of site-wide totals.
     *
     * @return Collection<int, ReportRow>
     */
    public function get(): Collection
    {
        $this->guard();

        $rows = $this->rowsFor($this->from, $this->to);

        if ($this->comparison !== Comparison::None) {
            $rows = $this->attachComparison($rows);
        }

        $rows = $this->sort($this->applyMinimums($rows));

        if ($this->limit !== null) {
            $rows = $rows->take($this->limit);
        }

        /** @var Collection<int, ReportRow> */
        return $rows->values();
    }

    /**
     * A single row of totals for the whole window.
     */
    public function total(): ReportRow
    {
        $first = (clone $this)->groupBy()->get()->first();

        return $first ?? new ReportRow;
    }

    /**
     * One row per bucket, for charting.
     *
     * Buckets with no data are returned as zeroes rather than omitted, so a
     * chart has a point for every day and a quiet Sunday is visible as a
     * trough rather than as a gap the eye interpolates across.
     *
     * @return Collection<int, ReportRow>
     */
    public function timeseries(): Collection
    {
        $this->guard();

        $buckets = Buckets::between($this->from, $this->to, $this->interval);

        if ($buckets === []) {
            return new Collection;
        }

        $first = $buckets[0];

        // The last bucket's exclusive end, and one second inside it: storage
        // wants the half-open bound, everything counting whole days wants the
        // inclusive one.
        $end = Buckets::next($buckets[count($buckets) - 1], $this->interval);
        $last = $end->subSecond();

        // One read for the whole range, split into buckets here. Asking
        // storage once per bucket made a thirty-day chart thirty queries and
        // an hourly chart over that range seven hundred and twenty — the cost
        // of a chart grew with how finely it was cut, which is backwards, and
        // it is the shape that turns a busy site's dashboard slow.
        $measured = $this->applyFilters($this->storage->aggregate(new AggregateQuery(
            from: $first,
            to: $end,
            period: $this->interval,
            metrics: $this->storedMetrics(),
            groupBy: $this->storageGroupBy(),
            filters: $this->filters,
            tenantId: $this->tenants->resolve(),
        )));

        /** @var array<int, list<ReportRow>> $byBucket */
        $byBucket = [];

        foreach ($measured as $row) {
            if ($row->bucket instanceof CarbonImmutable) {
                $byBucket[$row->bucket->getTimestamp()][] = $row;
            }
        }

        // Visitors are counted per day and cannot be cut finer (see
        // withVisitors). Asking for the visitors in one hour would return the
        // whole day's count for every hour of it — a flat line that reads as a
        // real hourly measurement. The metric is dropped from the row instead,
        // which renders as an em dash.
        $key = $this->countsVisitorsPerBucket() ? $this->visitorKeyFor() : null;
        $counts = $this->fetchVisitors([$key], $first, $last);

        $rows = [];

        foreach ($buckets as $bucket) {
            $stop = Buckets::next($bucket, $this->interval)->subSecond();

            $metrics = $this->metricsFor(
                new Collection($byBucket[$bucket->getTimestamp()] ?? []),
                $counts,
                $key,
                $bucket,
                $stop,
            );

            if (! $this->countsVisitorsPerBucket()) {
                unset($metrics[Metric::Visitors->value]);
            }

            $rows[] = new ReportRow(
                dimensions: [],
                metrics: $metrics,
                approximate: $this->isApproximate($bucket, $stop),
                bucket: $bucket,
            );
        }

        return new Collection($rows);
    }

    /**
     * How many visitors are on the site right now.
     *
     * The one genuinely realtime number Cairn reports, and the only one that
     * does not come from aggregates.
     */
    public function realtime(): int
    {
        return $this->presence->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_values(
            $this->get()->map(static fn (ReportRow $row): array => $row->toArray())->all()
        );
    }

    /**
     * The report as CSV, including a header row.
     */
    public function toCsv(): string
    {
        $rows = $this->get();

        if ($rows->isEmpty()) {
            return '';
        }

        $dimensions = array_keys($rows->first()->dimensions);
        $metrics = array_map(static fn (Metric $m): string => $m->value, $this->metrics);

        $handle = fopen('php://temp', 'r+');

        // @codeCoverageIgnoreStart
        // php://temp is a PHP-internal stream; opening it does not fail.
        if ($handle === false) {
            return '';
        }
        // @codeCoverageIgnoreEnd

        fputcsv($handle, [...$dimensions, ...$metrics], escape: '\\');

        foreach ($rows as $row) {
            $line = [];

            foreach ($dimensions as $dimension) {
                $line[] = $row->dimension($dimension);
            }

            foreach ($this->metrics as $metric) {
                $line[] = $row->metric($metric);
            }

            fputcsv($handle, $line, escape: '\\');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Refuse combinations that were never materialised.
     *
     * Done once, up front, so the error names what the caller asked for rather
     * than surfacing as an empty result they have to work backwards from.
     */
    private function guard(): void
    {
        foreach ($this->groupBy as $dimension) {
            if (! $dimension->isMaterialised()) {
                throw UnavailableDimensionException::notMaterialised($dimension);
            }
        }

        foreach (array_keys($this->filters) as $key) {
            $dimension = Dimension::from($key);

            if (! $dimension->isMaterialised()) {
                throw UnavailableDimensionException::notMaterialised($dimension);
            }

            // v1 rolls up one dimension at a time. Filtering on one while
            // grouping by another needs the pair, which is not stored.
            foreach ($this->groupBy as $grouped) {
                if ($grouped !== $dimension) {
                    throw UnavailableDimensionException::combination($grouped, $dimension);
                }
            }
        }

        // Two filters and no grouping is the same missing pair asked a
        // different way: narrowing to one country and one route describes an
        // intersection that was never measured.
        if ($this->groupBy === [] && count($this->filters) > 1) {
            $dimensions = array_map(Dimension::from(...), array_keys($this->filters));

            throw UnavailableDimensionException::combination($dimensions[0], $dimensions[1]);
        }

        if (in_array(Metric::Visitors, $this->metrics, true) && ! $this->visitorsAvailable()) {
            throw UnavailableDimensionException::metric(Metric::Visitors, $this->groupBy[0] ?? null);
        }
    }

    /**
     * Whether unique visitors are counted at the requested grouping.
     *
     * Counting happens as traffic arrives, against named dimensions, because a
     * set cardinality cannot be summed out of a rollup after the fact.
     */
    private function visitorsAvailable(): bool
    {
        if ($this->groupBy === []) {
            return true;
        }

        return count($this->groupBy) === 1 && $this->groupBy[0]->countsVisitors();
    }

    /**
     * Build the rows for a window.
     *
     * @return Collection<int, ReportRow>
     */
    private function rowsFor(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $measured = $this->storage->aggregate(new AggregateQuery(
            from: Buckets::align($from, $this->interval),
            to: Buckets::next(Buckets::align($to, $this->interval), $this->interval),
            period: $this->interval,
            metrics: $this->storedMetrics(),
            groupBy: $this->storageGroupBy(),
            filters: $this->filters,
            tenantId: $this->tenants->resolve(),
        ));

        $measured = $this->applyFilters($measured);

        if ($this->groupBy === []) {
            $key = $this->visitorKeyFor();
            $counts = $this->fetchVisitors([$key], $from, $to);

            return new Collection([
                new ReportRow(
                    dimensions: [],
                    metrics: $this->metricsFor($measured, $counts, $key, $from, $to),
                    approximate: $this->isApproximate($from, $to),
                ),
            ]);
        }

        $dimension = $this->groupBy[0];

        $groups = $measured->groupBy(
            fn (ReportRow $row): string => (string) ($row->dimension($dimension->value) ?? '')
        );

        // Every row's counter key, gathered before any row is built. A ranked
        // table asks the unique counter once for the whole table rather than
        // once per row per day — the difference between one round trip and
        // several thousand on a site with a lot of routes and a month selected.
        $keys = [];

        foreach ($groups->keys() as $value) {
            $keys[] = $this->visitorKeyFor($dimension, (string) $value);
        }

        $counts = $this->fetchVisitors($keys, $from, $to);

        /** @var Collection<int, ReportRow> */
        return $groups
            ->map(fn (Collection $group, string $value): ReportRow => new ReportRow(
                dimensions: [$dimension->value => $value],
                metrics: $this->metricsFor(
                    $group,
                    $counts,
                    $this->visitorKeyFor($dimension, $value),
                    $from,
                    $to,
                ),
                approximate: $this->isApproximate($from, $to),
            ))
            ->values();
    }

    /**
     * The grouping storage must read to answer this report.
     *
     * A report that filters without grouping — "how much traffic came from
     * Singapore" — still needs the country rollup, because the site-wide
     * "overall" rows carry no dimension to match against. Asking storage for
     * the ungrouped key and then filtering dimensionless rows in PHP discards
     * every one of them and reports zero, which is a plausible number and a
     * wrong one.
     *
     * The rows come back per country and are collapsed to a single total by
     * {@see self::rowsFor()}, since the caller asked for no grouping.
     *
     * @return list<Dimension>
     */
    private function storageGroupBy(): array
    {
        $narrowed = $this->narrowedDimension();

        return $narrowed instanceof Dimension ? [$narrowed] : $this->groupBy;
    }

    /**
     * The dimension this report is narrowed to, if it filters without grouping.
     *
     * The case that reads a single-dimension rollup and collapses it back to a
     * total, and therefore the case where some metrics have no figure to give.
     * {@see self::reports()}
     */
    private function narrowedDimension(): ?Dimension
    {
        if ($this->groupBy !== [] || $this->filters === []) {
            return null;
        }

        return Dimension::from(array_key_first($this->filters));
    }

    /**
     * Whether this report can put a figure against a metric.
     *
     * Narrowed to one dimension value, a metric measured only site-wide has
     * nothing to report. Unique visitors are the exception worth making: the
     * counter is written per route as traffic arrives, so one route's visitors
     * are a real number even though no rollup carries them.
     */
    private function reports(Metric $metric): bool
    {
        $narrowed = $this->narrowedDimension();

        if (! $narrowed instanceof Dimension || $metric->isMeasuredFor($narrowed)) {
            return true;
        }

        return $metric === Metric::Visitors && $narrowed->countsVisitors();
    }

    /**
     * Drop rows that do not match the configured filters.
     *
     * Applied here rather than in SQL because a filter can only ever be on the
     * dimension being grouped by, or on the dimension standing in for the
     * grouping — {@see self::guard()} rejects anything else — so the set being
     * filtered is already small.
     *
     * @param  Collection<int, ReportRow>  $rows
     * @return Collection<int, ReportRow>
     */
    private function applyFilters(Collection $rows): Collection
    {
        if ($this->filters === []) {
            return $rows;
        }

        /** @var Collection<int, ReportRow> */
        return $rows->filter(function (ReportRow $row): bool {
            foreach ($this->filters as $key => $accepted) {
                $value = (string) ($row->dimension($key) ?? '');

                if (! in_array($value, $accepted, true)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * Drop rows below a configured floor.
     *
     * @param  Collection<int, ReportRow>  $rows
     * @return Collection<int, ReportRow>
     */
    private function applyMinimums(Collection $rows): Collection
    {
        if ($this->minimums === []) {
            return $rows;
        }

        /** @var Collection<int, ReportRow> */
        return $rows->filter(function (ReportRow $row): bool {
            foreach ($this->minimums as $metric => $floor) {
                $value = $row->metrics[$metric] ?? null;

                if ($value === null || $value < $floor) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * Attach the comparison window's numbers to each row.
     *
     * @param  Collection<int, ReportRow>  $rows
     * @return Collection<int, ReportRow>
     */
    private function attachComparison(Collection $rows): Collection
    {
        $window = $this->comparison->windowFor($this->from, $this->to);

        // @codeCoverageIgnoreStart
        // windowFor() only returns null for Comparison::None, and the only
        // caller of this method already guards against that case.
        if ($window === null) {
            return $rows;
        }
        // @codeCoverageIgnoreEnd

        $previous = $this->rowsFor($window[0], $window[1])
            ->keyBy(fn (ReportRow $row): string => $this->keyOf($row));

        /** @var Collection<int, ReportRow> */
        return $rows->map(function (ReportRow $row) use ($previous): ReportRow {
            $match = $previous->get($this->keyOf($row));

            return new ReportRow(
                dimensions: $row->dimensions,
                metrics: $row->metrics,
                // An absent comparison row means zero, not "unknown": the
                // dimension value genuinely had no traffic in that window.
                previous: $match instanceof ReportRow
                    ? $match->metrics
                    : array_fill_keys(array_keys($row->metrics), 0.0),
                approximate: $row->approximate,
                bucket: $row->bucket,
            );
        });
    }

    /**
     * Every requested metric for one row of the report.
     *
     * @param  Collection<int, ReportRow>  $rows
     * @param  array<string, array<string, int>>  $counts
     * @return array<string, float>
     */
    private function metricsFor(
        Collection $rows,
        array $counts,
        ?string $key,
        CarbonImmutable $from,
        CarbonImmutable $to,
    ): array {
        $metrics = $this->derive(
            $this->withVisitors($this->sumMetrics($rows), $counts, $key, $from, $to),
        );

        if ($key !== null && $this->visitorsPruned($rows, $counts[$key] ?? [], $from, $to)) {
            unset($metrics[Metric::Visitors->value]);
        }

        return $metrics;
    }

    /**
     * Whether some of the visitors behind these rows have been pruned.
     *
     * Aggregates outlive the visitor counts: the counts are visitor-level data
     * and go with the raw entries, while a pageview total is kept for good. A
     * window reaching past that boundary has pageviews on days whose visitors
     * nobody can count any more, and summing what is left would report a
     * quarter's visitors as its last month's, or an old day's as zero. The
     * figure is withheld instead, which renders as an em dash.
     *
     * Read off the data rather than off the date alone. A day before the
     * boundary that prune has not reached yet still has its count, and a day
     * with no traffic had no visitors to lose.
     *
     * @param  Collection<int, ReportRow>  $rows
     * @param  array<string, int>  $counts  Day => visitors, for this row's key.
     */
    private function visitorsPruned(
        Collection $rows,
        array $counts,
        CarbonImmutable $from,
        CarbonImmutable $to,
    ): bool {
        if (! $this->visitorsSince instanceof CarbonImmutable || $from->greaterThanOrEqualTo($this->visitorsSince)) {
            return false;
        }

        $boundary = $this->visitorsSince->subSecond();

        foreach ($rows as $row) {
            if (! $row->bucket instanceof CarbonImmutable
                || ($row->metric(Metric::Pageviews) ?? 0.0) <= 0.0
                || $row->bucket->greaterThan($boundary)) {
                continue;
            }

            $end = Buckets::next($row->bucket, $this->interval)->subSecond()->min($to)->min($boundary);
            $found = 0;

            foreach (Buckets::between($row->bucket->max($from), $end, Period::Day) as $day) {
                $found += $counts[$day->format('Y-m-d')] ?? 0;
            }

            if ($found === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sum the stored metrics across every bucket in a set of rows.
     *
     * @param  Collection<int, ReportRow>  $rows
     * @return array<string, float>
     */
    private function sumMetrics(Collection $rows): array
    {
        $totals = [];

        foreach ($rows as $row) {
            foreach ($row->metrics as $metric => $value) {
                $totals[$metric] = ($totals[$metric] ?? 0.0) + $value;
            }
        }

        return $totals;
    }

    /**
     * Whether a bucket of the current interval can carry a visitor count.
     *
     * The unique counter is keyed by calendar day and cannot be subdivided:
     * the salt rotates every 24 hours, so a day is the smallest set there is
     * anything to deduplicate within. A day or month bucket is a whole number
     * of days and counts fine; an hour bucket has no set of its own.
     *
     * Totals over the whole window are unaffected — a "today" report still
     * reports today's visitors, because that window *is* a day.
     */
    private function countsVisitorsPerBucket(): bool
    {
        return $this->interval !== Period::Hour;
    }

    /**
     * The unique-counter key a row's visitors live under.
     *
     * Null when this report has no visitor figure to put against the row —
     * either because it did not ask for one, or because it is narrowed to a
     * dimension the counter was never written for.
     */
    private function visitorKeyFor(?Dimension $dimension = null, ?string $value = null): ?string
    {
        if (! in_array(Metric::Visitors, $this->metrics, true)) {
            return null;
        }

        $narrowed = $this->narrowedDimension();

        if ($narrowed instanceof Dimension) {
            // Narrowed to one value, the set to count is that value's own.
            // Falling through to "overall" would answer with the whole site's
            // visitors under the filter's heading.
            if (! $this->reports(Metric::Visitors)) {
                return null;
            }

            $dimension = $narrowed;
            $value = $this->filters[$narrowed->value][0] ?? null;
        }

        return $dimension instanceof Dimension ? $dimension->value.':'.$value : 'overall';
    }

    /**
     * Every daily count this report needs, in one request to the counter.
     *
     * The counter is asked for the whole grid — every key, every day — before
     * a single row is built. Reading it row by row is correct and is what the
     * first version did; it is also how a dashboard that returns instantly on
     * a quiet site takes seconds on a busy one, because the number of reads is
     * the number of rows times the number of days and neither is bounded.
     *
     * Only a counter that can answer in bulk is asked that way. A counter
     * written against the public contract alone predates the bulk method and
     * is still read one day and one key at a time — slower, and the same
     * numbers.
     *
     * @param  list<string|null>  $keys
     * @return array<string, array<string, int>>
     */
    private function fetchVisitors(array $keys, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $wanted = array_values(array_unique(array_filter(
            $keys,
            static fn (?string $key): bool => $key !== null,
        )));

        if ($wanted === []) {
            return [];
        }

        $days = array_map(
            static fn (CarbonImmutable $day): string => $day->format('Y-m-d'),
            Buckets::between($from, $to, Period::Day),
        );

        if ($this->uniques instanceof CountsUniquesInBulk) {
            return $this->uniques->counts($days, $wanted);
        }

        $counts = [];

        foreach ($wanted as $key) {
            $counts[$key] = [];

            foreach ($days as $day) {
                $counts[$key][$day] = $this->uniques->count($day, $key);
            }
        }

        return $counts;
    }

    /**
     * Add unique visitors, summed across the days in the window.
     *
     * Summing daily counts counts a returning visitor once per day they
     * visited. That is the direct consequence of rotating the salt every 24
     * hours — there is no cross-day identity to deduplicate against — and it
     * is why any row spanning more than a day is flagged approximate.
     *
     * `$to` is inclusive, like every other window in this class. It matters
     * here more than it looks: read as exclusive, a one-day bucket picks up
     * the following day as well, and every point on a chart reports its own
     * visitors plus tomorrow's.
     *
     * @param  array<string, float>  $totals
     * @param  array<string, array<string, int>>  $counts
     * @return array<string, float>
     */
    private function withVisitors(
        array $totals,
        array $counts,
        ?string $key,
        CarbonImmutable $from,
        CarbonImmutable $to,
    ): array {
        if ($key === null) {
            return $totals;
        }

        $visitors = 0;

        foreach (Buckets::between($from, $to, Period::Day) as $day) {
            $visitors += $counts[$key][$day->format('Y-m-d')] ?? 0;
        }

        $totals[Metric::Visitors->value] = (float) $visitors;

        return $totals;
    }

    /**
     * Recompute derived metrics from their stored components.
     *
     * A ratio with a zero denominator is omitted rather than reported as zero.
     * There is no bounce rate for zero sessions, and rendering 0% would be a
     * claim the data does not support.
     *
     * @param  array<string, float>  $totals
     * @return array<string, float>
     */
    private function derive(array $totals): array
    {
        $out = [];

        foreach ($this->metrics as $metric) {
            // Omitting renders as an em dash. Defaulting to zero would read as
            // "no sessions from Singapore", and keeping the unfiltered total
            // would be the site's number wearing the filter's label.
            if (! $this->reports($metric)) {
                continue;
            }

            $ratio = $metric->ratio();

            if ($ratio === null) {
                $out[$metric->value] = $totals[$metric->value] ?? 0.0;

                continue;
            }

            $denominator = $totals[$ratio['denominator']->value] ?? 0.0;

            if ($denominator === 0.0) {
                continue;
            }

            $out[$metric->value] = ($totals[$ratio['numerator']->value] ?? 0.0) / $denominator;
        }

        return $out;
    }

    /**
     * The additive metrics that must be read from storage.
     *
     * A derived metric is replaced by its components; the ratio is recomputed
     * on the way out.
     *
     * @return list<Metric>
     */
    private function storedMetrics(): array
    {
        $needed = [];

        foreach ($this->metrics as $metric) {
            $ratio = $metric->ratio();

            if ($ratio === null) {
                if ($metric->isStored()) {
                    $needed[$metric->value] = $metric;
                }

                continue;
            }

            $needed[$ratio['numerator']->value] = $ratio['numerator'];
            $needed[$ratio['denominator']->value] = $ratio['denominator'];
        }

        // What tells a day whose visitors were pruned from one that had none.
        if ($needed !== [] && in_array(Metric::Visitors, $this->metrics, true)) {
            $needed[Metric::Pageviews->value] = Metric::Pageviews;
        }

        return array_values($needed);
    }

    /**
     * Whether a row's numbers are estimates rather than exact counts.
     *
     * True whenever unique visitors are requested over more than one day,
     * because those are summed daily counts rather than a distinct count.
     */
    private function isApproximate(CarbonImmutable $from, CarbonImmutable $to): bool
    {
        if (! in_array(Metric::Visitors, $this->metrics, true) || ! $this->reports(Metric::Visitors)) {
            return false;
        }

        return count(Buckets::between($from, $to, Period::Day)) > 1;
    }

    /**
     * @param  Collection<int, ReportRow>  $rows
     * @return Collection<int, ReportRow>
     */
    private function sort(Collection $rows): Collection
    {
        if (! $this->orderBy instanceof Metric) {
            return $rows;
        }

        $metric = $this->orderBy;

        return $this->descending
            ? $rows->sortByDesc(static fn (ReportRow $row): float => $row->metric($metric) ?? 0.0)->values()
            : $rows->sortBy(static fn (ReportRow $row): float => $row->metric($metric) ?? 0.0)->values();
    }

    /**
     * A stable key for matching a row against its comparison row.
     */
    private function keyOf(ReportRow $row): string
    {
        return (string) json_encode($row->dimensions);
    }
}
