<?php

declare(strict_types=1);

namespace Divoto\Cairn\Integrations\Livewire;

use Divoto\Cairn\Enums\Comparison;
use Divoto\Cairn\Widgets\Filters;
use Divoto\Cairn\Widgets\Shipped\Overview;
use Divoto\Cairn\Widgets\Widget;
use Divoto\Cairn\Widgets\WidgetRegistry;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The Livewire dashboard.
 *
 * **A wrapper, not a second dashboard.** It renders the same Blade partials as
 * the server-rendered version and asks the same widgets for their rows. There
 * is no query in this class and no duplicated markup — a Livewire dashboard
 * that drifted from the Blade one would mean two sets of numbers to keep
 * honest, and only one of them would ever get checked.
 *
 * What it adds is filtering without a page load. Filter state is bound to the
 * query string with #[Url], so a Livewire view of the dashboard is still a
 * shareable link — the same property the Blade version has.
 *
 * **It does not poll.** Every driver renders a snapshot: the figures are as
 * fresh as the request that drew them and no fresher, and that is deliberately
 * the same answer under Blade, Livewire and Inertia. A Livewire dashboard that
 * quietly refreshed itself while the other two did not would make "how old is
 * this number?" depend on which wrapper you had chosen.
 *
 * Live-updating the two widgets where a stale figure actually misleads — live
 * visitors and the activity feed — is worth doing and is left to a later
 * release. It is not the one-line change it looks like: wire:poll refreshes
 * the whole component, so polling those two without re-running every other
 * widget's query means giving each of them a component of its own.
 */
final class Dashboard extends Component
{
    /**
     * Whether something else on the page already supplies the stylesheet.
     *
     * True when dropped into a host application's own layout, which is the
     * default and the case where the component has to bring its own styles.
     * Cairn's own page sets it false — the packaged layout inlines the same
     * stylesheet, and a second copy would be 18KB of duplicate CSS.
     */
    public bool $embedded = true;

    #[Url(as: 'range', keep: true)]
    public string $range = Filters::DEFAULT_RANGE;

    /** The first day of a window given as dates, which replaces `range`. */
    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'to', except: '')]
    public string $to = '';

    #[Url(as: 'compare', keep: true)]
    public string $compare = 'previous_period';

    #[Url(as: 'route', except: '')]
    public string $route = '';

    #[Url(as: 'country', except: '')]
    public string $country = '';

    #[Url(as: 'channel', except: '')]
    public string $channel = '';

    /**
     * Apply a dimension filter, or clear it when the same value is chosen
     * again.
     *
     * One at a time: selecting a country replaces a route filter rather than
     * adding to it, because v1 rolls up one dimension at a time and the pair
     * was never measured. {@see Filters::active()}
     */
    public function filterBy(string $dimension, string $value): void
    {
        if (! in_array($dimension, ['route', 'country', 'channel'], true)) {
            return;
        }

        $selected = $this->{$dimension} === $value ? '' : $value;

        $this->clearFilters();

        $this->{$dimension} = $selected;
    }

    public function clearFilters(): void
    {
        $this->route = '';
        $this->country = '';
        $this->channel = '';
    }

    public function render(): View
    {
        $filters = $this->filters();
        $registry = app(WidgetRegistry::class);

        $widgets = $registry->all();
        $overview = null;

        foreach ($widgets as $widget) {
            if ($widget instanceof Overview) {
                $overview = $widget;
            }
        }

        // The component's own view, not 'cairn::dashboard': that one carries
        // the page layout, and Livewire allows a component exactly one root
        // element. Both render the same partial, so the two dashboards cannot
        // drift apart.
        return app(ViewFactory::class)->make('cairn::livewire.dashboard', [
            'filters' => $filters,
            'widgets' => array_values(array_filter(
                $widgets,
                static fn (Widget $widget): bool => ! $widget instanceof Overview,
            )),
            'overview' => $overview,
            'series' => $overview?->series($filters),
            'path' => $this->path(),
        ]);
    }

    /**
     * The component's state, as the same Filters object the Blade dashboard
     * builds from the query string.
     */
    private function filters(): Filters
    {
        $dates = Filters::forDates($this->from, $this->to);

        return new Filters(
            range: $dates === null ? $this->range : Filters::CUSTOM_RANGE,
            comparison: Comparison::tryFrom($this->compare)
                ?? Comparison::PreviousPeriod,
            route: $this->route === '' ? null : $this->route,
            country: $this->country === '' ? null : $this->country,
            channel: $this->channel === '' ? null : $this->channel,
            from: $dates[0] ?? null,
            to: $dates[1] ?? null,
        );
    }

    private function path(): string
    {
        $path = config('cairn.dashboard.path');

        return is_string($path) && $path !== '' ? $path : 'cairn';
    }
}
