<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Listeners;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;
use Modules\Forum\Domain\Events\ForumContentModerated;
use Modules\Forum\Notifications\ContentModeratedNotification;
use Throwable;

/**
 * Tells whoever wrote it what moderation decided. Bots and deactivated accounts are not found; each notice
 * checks the rest again when delivered.
 */
final class NotifyAuthorsOfModeration implements ShouldQueue
{
    /** A long discussion may have many writers */
    private const int CHUNK = 200;

    public int $tries = 3;

    public function handle(ForumContentModerated $event): void
    {
        foreach (array_chunk($event->authorIds, self::CHUNK) as $ids) {
            $authors = UserModel::query()->whereKey($ids)->whereNull('anonymized_at')->get();
            if ($authors->isNotEmpty()) {
                Notification::send($authors, new ContentModeratedNotification($event->entryId));
            }
        }
    }

    public function failed(ForumContentModerated $event, Throwable $exception): void
    {
        report($exception);
    }
}
