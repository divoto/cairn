<?php

declare(strict_types=1);

namespace Divoto\Cairn\Annotations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Divoto\Cairn\Contracts\TenantResolver;
use Divoto\Cairn\Data\Annotation;
use Divoto\Cairn\Support\Tables;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Reads and writes the marks on the overview chart.
 *
 * Nothing here is measured from a visitor. An annotation is a note the
 * application's own people leave, which is why it has no retention window and
 * no part in `cairn:forget`.
 *
 * An annotation made where no tenant is resolved, as a deploy script's is,
 * belongs to the whole installation and is shown to every tenant. One made
 * inside a tenant is shown to that tenant alone.
 */
final readonly class Annotations
{
    /**
     * The longest label kept. More than this does not fit beside a chart.
     */
    public const MAX_LABEL = 120;

    public function __construct(
        private DatabaseManager $database,
        private TenantResolver $tenants,
    ) {}

    /**
     * @throws InvalidArgumentException When the label is blank.
     */
    public function add(string $label, ?CarbonInterface $at = null): Annotation
    {
        $label = mb_substr(trim($label), 0, self::MAX_LABEL);

        if ($label === '') {
            throw new InvalidArgumentException('An annotation needs a label.');
        }

        // Whole seconds, because that is what the column holds.
        $at = CarbonImmutable::instance($at ?? CarbonImmutable::now())->setTimezone('UTC')->startOfSecond();

        $id = $this->connection()->table(Tables::annotations())->insertGetId([
            'label' => $label,
            'annotated_at' => $at->toDateTimeString(),
            'tenant_id' => (string) $this->tenants->resolve(),
        ]);

        return new Annotation($id, $label, $at);
    }

    /**
     * The annotations in a window, inclusive at both ends, oldest first.
     *
     * @return list<Annotation>
     */
    public function between(CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->read(
            $this->visible()
                ->where('annotated_at', '>=', $from->toImmutable()->setTimezone('UTC')->toDateTimeString())
                ->where('annotated_at', '<=', $to->toImmutable()->setTimezone('UTC')->toDateTimeString())
                ->orderBy('annotated_at')
                ->orderBy('id'),
        );
    }

    /**
     * The most recent annotations, newest first.
     *
     * @return list<Annotation>
     */
    public function latest(int $limit = 20): array
    {
        return $this->read($this->visible()->orderByDesc('annotated_at')->orderByDesc('id')->limit($limit));
    }

    /**
     * Delete one annotation, returning whether there was one to delete.
     */
    public function delete(int $id): bool
    {
        return $this->visible()->where('id', $id)->delete() > 0;
    }

    private function visible(): Builder
    {
        return $this->connection()
            ->table(Tables::annotations())
            ->whereIn('tenant_id', array_values(array_unique(['', (string) $this->tenants->resolve()])));
    }

    /**
     * @return list<Annotation>
     */
    private function read(Builder $query): array
    {
        $annotations = [];

        foreach ($query->get(['id', 'label', 'annotated_at']) as $row) {
            $data = (array) $row;
            $id = $data['id'] ?? null;
            $label = $data['label'] ?? null;
            $at = $data['annotated_at'] ?? null;

            if (is_numeric($id) && is_string($label) && is_string($at)) {
                $annotations[] = new Annotation((int) $id, $label, CarbonImmutable::parse($at, 'UTC'));
            }
        }

        return $annotations;
    }

    private function connection(): Connection
    {
        return $this->database->connection(Tables::connection());
    }
}
