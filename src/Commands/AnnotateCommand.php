<?php

declare(strict_types=1);

namespace Divoto\Cairn\Commands;

use Carbon\CarbonImmutable;
use Divoto\Cairn\Annotations\Annotations;
use Illuminate\Console\Command;
use Throwable;

/**
 * Mark a moment on the overview chart, typically from a deploy script.
 */
final class AnnotateCommand extends Command
{
    protected $signature = 'cairn:annotate
        {label? : What happened, such as "Deployed v3"}
        {--at= : When it happened, in UTC unless it names an offset. Defaults to now}
        {--list : Show the most recent annotations}
        {--delete= : Delete the annotation with this id}';

    protected $description = 'Mark a deploy, a campaign or an outage on the overview chart';

    public function handle(Annotations $annotations): int
    {
        if ($this->option('list')) {
            return $this->list($annotations);
        }

        $delete = $this->option('delete');

        if ($delete !== null) {
            return $this->delete($annotations, $delete);
        }

        $label = $this->argument('label');

        if (! is_string($label) || trim($label) === '') {
            $this->components->error('Say what happened: php artisan cairn:annotate "Deployed v3"');

            return self::FAILURE;
        }

        $at = $this->option('at');

        try {
            $when = is_string($at) && $at !== '' ? CarbonImmutable::parse($at, 'UTC') : null;
        } catch (Throwable) {
            $this->components->error(sprintf('Could not read "%s" as a date.', is_string($at) ? $at : ''));

            return self::FAILURE;
        }

        $annotation = $annotations->add($label, $when);

        $this->components->info(sprintf(
            'Annotated %s UTC: %s',
            $annotation->at->format('Y-m-d H:i'),
            $annotation->label,
        ));

        return self::SUCCESS;
    }

    private function list(Annotations $annotations): int
    {
        $latest = $annotations->latest();

        if ($latest === []) {
            $this->components->info('There are no annotations yet.');

            return self::SUCCESS;
        }

        $this->table(['Id', 'When (UTC)', 'Label'], array_map(
            static fn ($annotation): array => [
                $annotation->id,
                $annotation->at->format('Y-m-d H:i'),
                $annotation->label,
            ],
            $latest,
        ));

        return self::SUCCESS;
    }

    private function delete(Annotations $annotations, mixed $id): int
    {
        if (! is_string($id) || ! ctype_digit($id) || ! $annotations->delete((int) $id)) {
            $this->components->error('There is no annotation with that id. See cairn:annotate --list.');

            return self::FAILURE;
        }

        $this->components->info('Annotation deleted.');

        return self::SUCCESS;
    }
}
