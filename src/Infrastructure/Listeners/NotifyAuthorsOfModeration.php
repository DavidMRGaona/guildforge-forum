<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Forum\Application\Contracts\ModerationToldInterface;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Events\ForumContentModerated;
use Modules\Forum\Domain\Repositories\ModerationLogRepositoryInterface;
use Modules\Forum\Infrastructure\Jobs\DeliverModerationNoticesJob;
use Throwable;

/**
 * Splits whoever is to be told of a moderation decision into batches, one DeliverModerationNoticesJob each:
 * a long discussion has many writers. What is shown again is told to whoever knew it was hidden, asked for
 * here, after the commit: from then on nobody else is told that it is.
 */
final class NotifyAuthorsOfModeration implements ShouldQueue
{
    public const int BATCH_SIZE = 100;

    /** A retry would queue the batches already queued a second time */
    public int $tries = 1;

    public function __construct(
        private readonly ModerationLogRepositoryInterface $log,
        private readonly ModerationToldInterface $told,
    ) {}

    public function handle(ForumContentModerated $event): void
    {
        $entry = $this->log->find($event->entryId);
        if (! $entry instanceof ModerationLogEntry) {
            return;
        }

        $accounts = $entry->action->takesAway()
            ? $event->authorIds
            : array_values(array_diff($this->told->believeHidden($entry), [strtolower((string) $entry->moderatorId)]));

        foreach (array_chunk($accounts, self::BATCH_SIZE) as $batch) {
            DeliverModerationNoticesJob::dispatch($entry->id, $batch);
        }
    }

    public function failed(ForumContentModerated $event, Throwable $exception): void
    {
        report($exception);
    }
}
