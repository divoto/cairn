<?php

declare(strict_types=1);

namespace Divoto\Cairn\Widgets\Shipped;

use Divoto\Cairn\Enums\Dimension;
use Divoto\Cairn\Enums\Metric;
use Divoto\Cairn\Support\Beacon;
use Divoto\Cairn\Widgets\DimensionWidget;

/**
 * Where people go when they leave by a link.
 *
 * Hidden until the recorder is switched on, like any panel that could never
 * have anything to show.
 */
final class OutboundLinks extends DimensionWidget
{
    public function key(): string
    {
        return 'outbound-links';
    }

    public function title(): string
    {
        return 'Outbound links';
    }

    public function description(): string
    {
        return 'The sites your links sent people to. Only the host is stored, never the full address.';
    }

    public function isAvailable(): bool
    {
        return Beacon::recordsOutbound();
    }

    protected function dimension(): Dimension
    {
        return Dimension::OutboundHost;
    }

    /**
     * @return list<Metric>
     */
    protected function defaultMetrics(): array
    {
        return [Metric::OutboundClicks];
    }
}
