<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Listeners;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Notifications\Events\NotificationSent;
use Modules\Forum\Application\Contracts\ModerationToldInterface;
use Modules\Forum\Application\Services\ForumBrowser;
use Modules\Forum\Notifications\ContentModeratedNotification;
use Throwable;

/**
 * Writes down who was told of a moderation decision, once a notice really went out (forum#222).
 */
final readonly class RememberWhoWasTold
{
    public function __construct(
        private ModerationToldInterface $told,
    ) {}

    public function handle(NotificationSent $event): void
    {
        // The bell answers nothing when it kept no notice
        if (! $event->notification instanceof ContentModeratedNotification || $event->response === null || ! $event->notifiable instanceof Authenticatable) {
            return;
        }

        try {
            $this->told->remember($event->notification->entryId, (string) ForumBrowser::accountId($event->notifiable));
        } catch (Throwable $exception) {
            // It is out already: failing now would send it again
            report($exception);
        }
    }
}
