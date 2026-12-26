@php
    use Divoto\Cairn\Enums\Metric;
    use Divoto\Cairn\Enums\Period;
    use Divoto\Cairn\Support\Buckets;
    use Divoto\Cairn\Support\Chart;
    use Divoto\Cairn\Support\Format;

    $row = $widget->rows($filters)->first();
    $schema = $widget->schema();
    $points = $series ?? collect();
    $interval = $filters->interval();

    // Visitors are counted per calendar day, so an hourly series has no
    // visitor figure to show. Said once here rather than repeated as an
    // em dash the reader has to interpret.
    $hourly = $interval === Period::Hour;

    // Buckets that have not happened yet hold no measurement. Drawn, they
    // would take the line down to zero at the next hour and read as traffic
    // stopping. The axis still covers them, so the day keeps its full width.
    $slots = $points->count();
    $now = Carbon\CarbonImmutable::now('UTC');
    $drawn = $points->values()->filter(
        fn ($p) => $p->bucket === null
            || $p->bucket->lessThanOrEqualTo($now)
            || ($p->metric(Metric::Pageviews) ?? 0.0) > 0.0
    )->values();
@endphp

<div class="stats">
    @foreach ($schema->metrics as $metric)
        @php
            $value = $row?->metric($metric);
            $change = $row?->change($metric);
        @endphp
        <div>
            <p class="stat-label">
                {{ $metric->label() }}
                @if ($metric === Metric::Visitors && $row?->approximate && $value !== null)
                    <abbr class="approx"
                          title="Summed daily counts. Cairn's salt rotates every 24 hours, so a visitor returning on another day is counted again — there is no cross-day identity to deduplicate against.">~</abbr>
                @endif
            </p>
            <div class="stat-value">{{ Format::metric($metric, $value) }}</div>

            @if ($change === null)
                <div class="stat-change flat">
                    {{ $filters->comparison === Divoto\Cairn\Enums\Comparison::None ? '' : 'No comparison' }}
                </div>
            @else
                <div class="stat-change {{ $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat') }}">
                    {{ $change > 0 ? '↑' : ($change < 0 ? '↓' : '→') }}
                    {{ number_format(abs($change) * 100, 1) }}%
                </div>
            @endif
        </div>
    @endforeach
</div>

{{-- A total that spans days whose visitors were pruned is withheld rather
     than under-reported, and an em dash on its own does not say why. --}}
@if (! $filters->isFiltered() && $row !== null && $row->metric(Metric::Visitors) === null && ($row->metric(Metric::Pageviews) ?? 0) > 0)
    <p class="panel-note withheld">
        Visitors are blank because this period reaches further back than daily visitor
        counts are kept ({{ config('cairn.retention.entries') }} days). Pageviews and sessions are complete.
    </p>
@endif

@if ($drawn->isNotEmpty())
    @php
        $pageviews = $drawn->map(fn ($p) => $p->metric(Metric::Pageviews) ?? 0.0)->all();
        $visitors = $drawn->map(fn ($p) => $p->metric(Metric::Visitors))->all();
        $showVisitors = array_filter($visitors, fn ($v) => $v !== null) !== [];

        $axis = Chart::axis(max([...$pageviews, ...array_map(fn ($v) => $v ?? 0.0, $visitors)]));
        $viewRuns = Chart::runs($pageviews, $slots, $axis['max']);
        $visitorRuns = $showVisitors ? Chart::runs($visitors, $slots, $axis['max']) : [];

        // The high point is the one figure worth a permanent label. A tie
        // goes to the first, and a flat zero has no peak.
        $peakAt = array_search(max($pageviews), $pageviews, true);
        $peakAt = max($pageviews) > 0 && count($pageviews) > 1 ? $peakAt : null;

        // The line ends at the bucket still being filled, if the window
        // includes one.
        $last = $drawn->last();
        $live = $last?->bucket !== null && Buckets::align($now, $interval)->equalTo($last->bucket);

        // Annotations land on the bucket they happened in.
        $marks = [];

        foreach ($widget->annotations($filters) as $annotation) {
            foreach ($points->values() as $index => $point) {
                if ($point->bucket?->equalTo(Buckets::align($annotation->at, $interval))) {
                    $marks[$index][] = $annotation;
                }
            }
        }

        // A day or a month on the chart opens as that day or that month.
        $open = function ($bucket) use ($interval, $hourly, $filters, $path) {
            if ($hourly || $bucket === null) {
                return null;
            }

            return url($path).'?'.http_build_query($filters->toQuery([
                'from' => $bucket->format('Y-m-d'),
                'to' => Buckets::next($bucket, $interval)->subSecond()->format('Y-m-d'),
            ]));
        };

        $band = 100 / max(1, $slots - 1);
    @endphp

    @if ($showVisitors)
        <ul class="legend">
            <li><i class="key key-views"></i> Pageviews</li>
            <li><i class="key key-visitors"></i> Visitors</li>
        </ul>
    @endif

    <div class="chart">
        <div class="chart-y" aria-hidden="true">
            @foreach ($axis['ticks'] as $tick)
                <span style="top: {{ Chart::y($tick, $axis['max']) }}%">{{ Format::count($tick) }}</span>
            @endforeach
        </div>

        <div class="chart-plot">
            {{-- Stretched to the panel, so only shapes live in here. Text and
                 dots would stretch with it, and are placed over it instead. --}}
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" role="img"
                 aria-label="Pageviews over {{ strtolower($filters->rangeLabel()) }}. The figures are in the table below.">
                <defs>
                    <linearGradient id="cairn-fill" x1="0" y1="0" x2="0" y2="1">
                        <stop class="fill-top" offset="0" />
                        <stop class="fill-bottom" offset="1" />
                    </linearGradient>
                </defs>

                @foreach ($axis['ticks'] as $tick)
                    <line class="chart-grid" x1="0" x2="100"
                          y1="{{ Chart::y($tick, $axis['max']) }}" y2="{{ Chart::y($tick, $axis['max']) }}" />
                @endforeach

                <g class="chart-draw">
                    @foreach ($viewRuns as $run)
                        <path class="chart-area" d="{{ Chart::area($run) }}" />
                    @endforeach
                    @foreach ($visitorRuns as $run)
                        <path class="chart-line line-visitors" d="{{ Chart::path($run) }}" />
                    @endforeach
                    @foreach ($viewRuns as $run)
                        <path class="chart-line line-views" d="{{ Chart::path($run) }}" />
                    @endforeach
                </g>
            </svg>

            @foreach ($marks as $index => $annotations)
                <span class="chart-mark" aria-hidden="true" style="left: {{ Chart::x($index, $slots) }}%"></span>
            @endforeach

            @if ($peakAt !== null)
                <span class="chart-peak {{ Chart::x($peakAt, $slots) > 97 ? 'at-end' : (Chart::x($peakAt, $slots) < 3 ? 'at-start' : '') }}" aria-hidden="true"
                      style="left: {{ Chart::x($peakAt, $slots) }}%; top: {{ Chart::y($pageviews[$peakAt], $axis['max']) }}%">
                    <b>{{ Format::count($pageviews[$peakAt]) }}</b>
                </span>
            @endif

            @if ($live)
                <span class="chart-now" aria-hidden="true"
                      style="left: {{ Chart::x(count($pageviews) - 1, $slots) }}%; top: {{ Chart::y($pageviews[count($pageviews) - 1], $axis['max']) }}%"></span>
            @endif

            {{-- One column per point, so the readout is reachable anywhere
                 above or below a value. It is drawn with CSS alone, and hidden
                 from assistive technology and the tab order because the table
                 below holds the same figures and the same links. --}}
            <div class="chart-points" aria-hidden="true">
                @foreach ($drawn as $index => $point)
                    @php
                        $x = Chart::x($index, $slots);
                        $href = $open($point->bucket);
                        $side = $x > 75 ? 'tip-left' : ($x < 25 ? 'tip-right' : '');
                    @endphp
                    <{{ $href ? 'a' : 'span' }} class="chart-hit {{ $side }}"
                        @if ($href) href="{{ $href }}" tabindex="-1" @endif
                        style="left: {{ round($x - $band / 2, 3) }}%; width: {{ round($band, 3) }}%">
                        <i class="chart-dot dot-views" style="top: {{ Chart::y($pageviews[$index], $axis['max']) }}%"></i>
                        @if ($visitors[$index] !== null)
                            <i class="chart-dot dot-visitors" style="top: {{ Chart::y($visitors[$index], $axis['max']) }}%"></i>
                        @endif
                        <span class="chart-tip">
                            <span class="tip-when">{{ Format::bucket($point->bucket, $interval) }}</span>
                            <span class="tip-row"><i class="key key-views"></i><b>{{ number_format($pageviews[$index]) }}</b> pageviews</span>
                            @if ($visitors[$index] !== null)
                                <span class="tip-row"><i class="key key-visitors"></i><b>{{ number_format($visitors[$index]) }}</b> visitors</span>
                            @endif
                            @foreach ($marks[$index] ?? [] as $annotation)
                                <span class="tip-note">{{ $annotation->label }}</span>
                            @endforeach
                        </span>
                    </{{ $href ? 'a' : 'span' }}>
                @endforeach
            </div>
        </div>

        <div class="chart-x" aria-hidden="true">
            @foreach (Chart::labels($slots) as $index)
                <span class="{{ $index === 0 ? 'at-start' : ($index === $slots - 1 ? 'at-end' : '') }}"
                      style="left: {{ Chart::x($index, $slots) }}%">{{ Format::tick($points->values()[$index]->bucket, $interval) }}</span>
            @endforeach
        </div>
    </div>

    @if ($marks !== [])
        <ul class="annotations" aria-label="Annotations">
            @foreach ($marks as $annotations)
                @foreach ($annotations as $annotation)
                    <li>
                        <time datetime="{{ $annotation->at->toIso8601String() }}">{{ $annotation->at->format($hourly ? 'H:i' : 'M j, H:i') }}</time>
                        {{ $annotation->label }}
                    </li>
                @endforeach
            @endforeach
        </ul>
    @endif

    {{-- Every chart has a table. A line drawn as an image is unreadable to a
         screen reader and unusable to anyone who needs the actual figures. --}}
    <details class="data">
        <summary>Show these figures as a table</summary>

        <table>
            <caption>
                Pageviews and visitors per {{ $interval->value }}
                @if ($hourly)
                    — visitors are counted per day, because the visitor salt
                    rotates every 24 hours and there is no smaller set to
                    deduplicate within, so no hourly figure exists.
                @endif
            </caption>
            <thead>
                <tr>
                    <th scope="col">Period</th>
                    <th scope="col" class="num">Pageviews</th>
                    <th scope="col" class="num">Visitors</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($drawn as $point)
                    <tr>
                        <th scope="row">
                            @if ($href = $open($point->bucket))
                                <a href="{{ $href }}">{{ Format::bucket($point->bucket, $interval) }}</a>
                            @else
                                {{ Format::bucket($point->bucket, $interval) }}
                            @endif
                        </th>
                        <td class="num">{{ Format::metric(Metric::Pageviews, $point->metric(Metric::Pageviews)) }}</td>
                        <td class="num">{{ Format::metric(Metric::Visitors, $point->metric(Metric::Visitors)) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </details>
@else
    <p class="empty">Nothing recorded in this period.</p>
@endif
