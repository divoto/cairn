<?php

declare(strict_types=1);

namespace Divoto\Cairn\Data;

use Carbon\CarbonImmutable;

/**
 * A moment somebody marked on the chart: a deploy, a campaign, an outage.
 */
final readonly class Annotation
{
    public function __construct(
        public int $id,
        public string $label,
        public CarbonImmutable $at,
    ) {}

    /**
     * @return array{id: int, label: string, at: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'at' => $this->at->toIso8601String(),
        ];
    }
}
