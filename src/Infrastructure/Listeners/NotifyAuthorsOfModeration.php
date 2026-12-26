<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Queue;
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

    public int $tries = 3;

    public function __construct(
        private readonly ModerationLogRepositoryInterface $log,
        private readonly ModerationToldInterface $told,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(ForumContentModerated $event): void
    {
        $entry = $this->log->find($event->entryId);
        if (! $entry instanceof ModerationLogEntry) {
            return;
        }

        $accounts = $entry->action->takesAway()
            ? $event->authorIds
            : array_values(array_diff($this->told->believeHidden($entry), [strtolower((string) $entry->moderatorId)]));

        $batches = array_map(static fn (array $batch): DeliverModerationNoticesJob => new DeliverModerationNoticesJob($entry->id, $batch), array_chunk($accounts, self::BATCH_SIZE));
        if ($batches !== []) {
            // All at once: either every batch waits in the queue or none does, so a retry repeats nobody
            Queue::bulk($batches);
        }
    }

    public function failed(ForumContentModerated $event, Throwable $exception): void
    {
        report($exception);
    }
}
