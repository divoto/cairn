{{--
    The dashboard body, without a shell.

    Shared verbatim by the server-rendered page and the Livewire adapter, so
    the two cannot drift into rendering different numbers. Neither the page
    layout nor the Livewire component's single root element belongs here —
    each wrapper supplies its own.

    Expects: $path, $filters, $overview, $series, $widgets.
--}}
@php
    use Divoto\Cairn\Widgets\WidgetLayout;

    $query = fn (array $overrides = []) => url($path).'?'.http_build_query($filters->toQuery($overrides));
@endphp

{{-- Filters live entirely in the URL: links, and one GET form for a window of
     dates. It works with JavaScript disabled and every state is bookmarkable. --}}
<nav class="filters" aria-label="Filters">
    <div class="ranges" role="group" aria-label="Date range">
        @foreach (Divoto\Cairn\Widgets\Filters::ranges() as $value => $label)
            <a href="{{ $query(['range' => $value]) }}"
               @if ($filters->range === $value) aria-current="true" @endif>{{ $label }}</a>
        @endforeach
    </div>

    @php
        [$from, $to] = $filters->window();
        $earlier = $filters->shifted(-1);
        $later = $filters->shifted(1);
    @endphp

    <form class="dates @if ($filters->isCustom()) is-active @endif" method="get" action="{{ url($path) }}" aria-label="Choose dates">
        <a class="step" href="{{ $query($earlier) }}" aria-label="Previous period">‹</a>

        <label><span>From</span>
            <input type="date" name="from" value="{{ $from->format('Y-m-d') }}" max="{{ now('UTC')->format('Y-m-d') }}" required>
        </label>
        <span class="dash" aria-hidden="true">–</span>
        <label><span>To</span>
            <input type="date" name="to" value="{{ $to->format('Y-m-d') }}" max="{{ now('UTC')->format('Y-m-d') }}">
        </label>

        {{-- What else the page is showing survives a change of dates. --}}
        @foreach ($filters->toQuery(['range' => null, 'from' => null, 'to' => null]) as $name => $value)
            @if (! in_array($name, ['range', 'from', 'to'], true))
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endif
        @endforeach

        <button type="submit">Show</button>

        @if ($later !== null)
            <a class="step" href="{{ $query($later) }}" aria-label="Next period">›</a>
        @else
            <span class="step" aria-hidden="true">›</span>
        @endif
    </form>

    @if ($filters->isFiltered())
        <div class="chips">
            @foreach ($filters->active() as $dimension => $value)
                @php
                    // Chips read what the table reads: a chip saying "country
                    // PK" while the row above it says "Pakistan" looks like two
                    // different filters.
                    $enum = Divoto\Cairn\Enums\Dimension::tryFrom($dimension);
                @endphp
                <a class="chip" href="{{ url($path).'?'.http_build_query($filters->with($dimension, null)->toQuery()) }}"
                   aria-label="Remove the {{ $dimension }} filter">
                    <b>{{ $dimension }}</b> {{ $enum?->display($value) ?? $value }} <span aria-hidden="true">✕</span>
                </a>
            @endforeach
        </div>
    @endif
</nav>

@if ($overview)
    <section class="panel panel-wide" aria-labelledby="w-overview">
        <div class="panel-head">
            <h2 id="w-overview">{{ $overview->title() }}</h2>
            <p class="panel-note">
                {{ $filters->rangeLabel() }}
                @if ($filters->comparison !== Divoto\Cairn\Enums\Comparison::None)
                    · compared with the {{ strtolower($filters->comparison->label()) }}
                @endif
            </p>
        </div>

        <x-cairn::overview :widget="$overview" :filters="$filters" :series="$series" :path="$path" />
    </section>
@endif

<div class="grid">
    @foreach ($widgets as $widget)
        @php
            $schema = $widget->schema();
            $rows = $widget->rows($filters);
        @endphp

        <section class="panel @if ($schema->isWide()) panel-wide @endif"
                 aria-labelledby="w-{{ $widget->key() }}">
            <div class="panel-head">
                <h2 id="w-{{ $widget->key() }}">{{ $widget->title() }}</h2>
                @if ($widget->description())
                    <p class="panel-note">{{ $widget->description() }}</p>
                @endif

                {{-- A table grouped by one dimension cannot also be narrowed
                     by another — v1 rolls up one dimension at a time — so a
                     panel that is still site-wide says so rather than letting
                     the filter above it imply otherwise. --}}
                @if ($filters->isFiltered() && $schema->dimension !== $filters->dimension())
                    <p class="panel-note unfiltered">Site-wide — not narrowed by the {{ $filters->dimension() }} filter.</p>
                @endif
            </div>

            @if ($rows->isEmpty())
                <p class="empty">{{ $schema->emptyMessage() }}</p>
            @elseif ($schema->layout === WidgetLayout::Stat)
                <x-cairn::stat :rows="$rows" />
            @elseif ($schema->layout === WidgetLayout::Feed)
                <x-cairn::feed :rows="$rows" />
            @else
                <x-cairn::table
                    :rows="$rows"
                    :schema="$schema"
                    :filters="$filters"
                    :path="$path"
                    :title="$widget->title()" />
            @endif
        </section>
    @endforeach
</div>
