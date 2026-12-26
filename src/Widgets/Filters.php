<?php

declare(strict_types=1);

namespace Divoto\Cairn\Widgets;

use Carbon\CarbonImmutable;
use Divoto\Cairn\Enums\Comparison;
use Divoto\Cairn\Enums\Period;
use Illuminate\Http\Request;

/**
 * What the dashboard is currently showing.
 *
 * Every filter lives in the query string, so every view of the dashboard is a
 * URL: linkable, bookmarkable, shareable with a colleague, and reachable with
 * JavaScript disabled. Nothing about the current view is held in a session or
 * in component state.
 */
final readonly class Filters
{
    /**
     * The ranges the dashboard offers, as day counts.
     *
     * The one-click windows. Any other window is a pair of dates, `from` and
     * `to`; see {@see self::forDates()}.
     *
     * @var array<string, int>
     */
    private const RANGES = [
        'today' => 1,
        '7d' => 7,
        '30d' => 30,
        '90d' => 90,
        '12m' => 365,
    ];

    /**
     * The range the dashboard opens on, and falls back to for one it does
     * not recognise.
     */
    public const DEFAULT_RANGE = 'today';

    /**
     * What `range` reads as when the window was given as dates.
     *
     * Not a value the URL accepts: a window of dates is written as the dates.
     */
    public const CUSTOM_RANGE = 'custom';

    /**
     * The longest window two dates may span.
     *
     * A window of dates is charted by day, because a month bucket would count
     * days outside the dates that were asked for. A year of points is as many
     * as that chart can usefully hold.
     */
    public const MAX_DAYS = 366;

    public function __construct(
        public string $range = self::DEFAULT_RANGE,
        public Comparison $comparison = Comparison::PreviousPeriod,
        public ?string $route = null,
        public ?string $country = null,
        public ?string $channel = null,
        public ?string $language = null,
        public ?string $screenClass = null,
        public ?string $entryPage = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
    ) {}

    /**
     * Read the filters out of a request's query string.
     */
    public static function fromRequest(Request $request): self
    {
        $range = $request->query('range');
        $comparison = $request->query('compare');
        $dates = self::forDates($request->query('from'), $request->query('to'));

        return new self(
            range: match (true) {
                $dates !== null => self::CUSTOM_RANGE,
                is_string($range) && isset(self::RANGES[$range]) => $range,
                default => self::DEFAULT_RANGE,
            },
            comparison: is_string($comparison)
                ? (Comparison::tryFrom($comparison) ?? Comparison::PreviousPeriod)
                : Comparison::PreviousPeriod,
            route: self::string($request, 'route'),
            country: self::string($request, 'country'),
            channel: self::string($request, 'channel'),
            language: self::string($request, 'language'),
            screenClass: self::string($request, 'screen_class'),
            entryPage: self::string($request, 'entry_url'),
            from: $dates[0] ?? null,
            to: $dates[1] ?? null,
        );
    }

    /**
     * Read a window out of two `Y-m-d` dates, or null if there is none to read.
     *
     * One date on its own is that single day. A person filling in a form gets
     * the window they evidently meant: dates the wrong way round are swapped,
     * an end in the future stops at today, and a window past
     * {@see self::MAX_DAYS} keeps its most recent part. The label always names
     * the dates actually shown.
     *
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    public static function forDates(mixed $from, mixed $to): ?array
    {
        $from = self::date($from);
        $to = self::date($to);

        $start = $from ?? $to;
        $end = $to ?? $from;

        if (! $start instanceof CarbonImmutable || ! $end instanceof CarbonImmutable) {
            return null;
        }

        if ($start->greaterThan($end)) {
            [$start, $end] = [$end, $start];
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();
        $end = $end->min($today);
        $start = $start->min($end)->max($end->subDays(self::MAX_DAYS - 1));

        return [$start, $end->endOfDay()];
    }

    /**
     * A calendar date in `Y-m-d`, or null for anything else.
     *
     * Compared against its own round trip, because PHP reads `2026-02-31` as
     * the third of March rather than refusing it.
     */
    public static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * Whether the window is a pair of dates rather than a named range.
     */
    public function isCustom(): bool
    {
        return $this->from instanceof CarbonImmutable && $this->to instanceof CarbonImmutable;
    }

    /**
     * The window of the same length immediately before or after this one, as
     * query-string overrides, or null when it would start in the future.
     *
     * @return array{from: string, to: string}|null
     */
    public function shifted(int $direction): ?array
    {
        [$from, $to] = $this->window();

        $days = (int) round($from->diffInDays($to->addSecond(), true)) * ($direction < 0 ? -1 : 1);
        $start = $from->addDays($days);
        $today = CarbonImmutable::now('UTC')->endOfDay();

        if ($start->greaterThan($today)) {
            return null;
        }

        return [
            'from' => $start->format('Y-m-d'),
            'to' => $to->addDays($days)->min($today)->format('Y-m-d'),
        ];
    }

    /**
     * The window this range covers. A named range ends at the end of today.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function window(): array
    {
        if ($this->from instanceof CarbonImmutable && $this->to instanceof CarbonImmutable) {
            return [$this->from, $this->to];
        }

        $days = self::RANGES[$this->range] ?? self::RANGES[self::DEFAULT_RANGE];
        $to = CarbonImmutable::now('UTC')->endOfDay();

        return [$to->subDays($days - 1)->startOfDay(), $to];
    }

    /**
     * The bucket size to chart this range at.
     *
     * A single day is shown hour by hour; a year month by month. Charting a
     * year in days would put 365 points on an axis that can legibly hold
     * about a dozen.
     */
    public function interval(): Period
    {
        if ($this->from instanceof CarbonImmutable && $this->to instanceof CarbonImmutable) {
            return $this->from->isSameDay($this->to) ? Period::Hour : Period::Day;
        }

        return match ($this->range) {
            'today' => Period::Hour,
            '12m' => Period::Month,
            default => Period::Day,
        };
    }

    /**
     * The ranges available, mapped to their labels.
     *
     * @return array<string, string>
     */
    public static function ranges(): array
    {
        return [
            'today' => 'Today',
            '7d' => 'Last 7 days',
            '30d' => 'Last 30 days',
            '90d' => 'Last 90 days',
            '12m' => 'Last 12 months',
        ];
    }

    /**
     * The label for the current range.
     */
    public function rangeLabel(): string
    {
        if ($this->from instanceof CarbonImmutable && $this->to instanceof CarbonImmutable) {
            return $this->from->isSameDay($this->to)
                ? $this->from->toFormattedDateString()
                : $this->from->toFormattedDateString().' – '.$this->to->toFormattedDateString();
        }

        return self::ranges()[$this->range] ?? self::ranges()[self::DEFAULT_RANGE];
    }

    /**
     * Whether a dimension filter is applied.
     */
    public function isFiltered(): bool
    {
        return $this->active() !== [];
    }

    /**
     * The active dimension filter, for display as a removable chip.
     *
     * **At most one.** v1 materialises single-dimension rollups, so "traffic
     * from Singapore" is a number that was measured and "traffic from
     * Singapore on the pricing page" is not. Two filters at once would name a
     * figure nothing can answer, so a hand-written URL carrying both is read
     * as the first by this precedence rather than half-honoured.
     *
     * @return array<string, string>
     */
    public function active(): array
    {
        foreach ([
            'route' => $this->route,
            'country' => $this->country,
            'channel' => $this->channel,
            'language' => $this->language,
            'screen_class' => $this->screenClass,
            'entry_url' => $this->entryPage,
        ] as $dimension => $value) {
            if ($value !== null) {
                return [$dimension => $value];
            }
        }

        return [];
    }

    /**
     * The dimension currently filtered on, if any.
     */
    public function dimension(): ?string
    {
        return array_key_first($this->active());
    }

    /**
     * These filters as query-string parameters.
     *
     * @param  array<string, string|null>  $overrides
     * @return array<string, string>
     */
    public function toQuery(array $overrides = []): array
    {
        // A window is a name or a pair of dates, never both. An override of
        // either kind replaces whichever this one is.
        $window = match (true) {
            isset($overrides['range']) || isset($overrides['from']) => [],
            $this->from instanceof CarbonImmutable && $this->to instanceof CarbonImmutable => [
                'from' => $this->from->format('Y-m-d'),
                'to' => $this->to->format('Y-m-d'),
            ],
            default => ['range' => $this->range],
        };

        // Only the honoured filter is written back, so a link built from a
        // URL carrying two never propagates the one that was ignored.
        $query = array_merge($window, [
            'compare' => $this->comparison->value,
        ], $this->active(), $overrides);

        return array_filter(
            $query,
            static fn (?string $value): bool => $value !== null && $value !== '',
        );
    }

    /**
     * A copy filtered by one dimension, replacing whatever was set before.
     *
     * Selecting a country while a route is selected *replaces* it rather than
     * adding to it, for the reason given on {@see self::active()}: the pair
     * was never rolled up. Passing null clears the filter entirely.
     */
    public function with(string $dimension, ?string $value): self
    {
        return new self(
            range: $this->range,
            comparison: $this->comparison,
            route: $dimension === 'route' ? $value : null,
            country: $dimension === 'country' ? $value : null,
            channel: $dimension === 'channel' ? $value : null,
            language: $dimension === 'language' ? $value : null,
            screenClass: $dimension === 'screen_class' ? $value : null,
            entryPage: $dimension === 'entry_url' ? $value : null,
            from: $this->from,
            to: $this->to,
        );
    }

    private static function string(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        // Length-capped: these end up in a query against an indexed column,
        // and an unbounded value from a URL is an invitation.
        return $trimmed === '' ? null : mb_substr($trimmed, 0, 255);
    }
}
