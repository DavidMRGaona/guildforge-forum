<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Events\ForumContentModerated;
use Modules\Forum\Domain\Repositories\ModerationLogRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * Announces, after the commit, what moderation took away and what it gives back, with everybody to tell
 * (forum#222). A whole discussion takes the posts of others with it: each person who wrote in it is told,
 * once. Never whoever did it, and what was hidden before its author was told why is given back in silence.
 */
final readonly class ModerationAnnouncer
{
    public function __construct(
        private PostRepositoryInterface $posts,
        private ModerationLogRepositoryInterface $log,
        private ImpersonationContextInterface $impersonation,
    ) {}

    /**
     * Whoever wrote something in the discussion that would go with it. Asked for before deleting it: nothing
     * is left to ask afterwards. What moderation had hidden, or its author deleted, was gone already.
     *
     * @return list<string>
     */
    public function writersIn(DiscussionId $id): array
    {
        return $this->posts->authorsIn($id, PostStatus::Visible, PostStatus::Pending);
    }

    /**
     * @param  list<string>  $writers  whoever else wrote in the discussion, when it takes their posts too
     */
    public function announce(ModerationLogEntry $entry, array $writers = []): void
    {
        $silent = [$entry->moderatorId];
        $undone = $entry->action->undoes();
        if ($undone instanceof ModerationAction) {
            $hidden = $this->lastHidden($entry, $undone);
            if ($hidden?->reasonForAuthor() === null) {
                return;
            }
            // Whoever hid something of their own was not told then either
            $silent[] = $hidden->moderatorId;
        } elseif (! $entry->action->takesAway()) {
            return;
        }

        $authors = array_map(strtolower(...), array_filter([$entry->subjectUserId, ...$writers], is_string(...)));
        $authors = array_values(array_diff(array_unique($authors), array_map(static fn (?string $id): string => strtolower((string) $id), $silent)));
        if ($authors === [] || $this->impersonation->isActive()) {
            return;
        }

        $event = new ForumContentModerated($entry->id, $authors);
        DB::afterCommit(static fn () => event($event));
    }

    private function lastHidden(ModerationLogEntry $shown, ModerationAction $undone): ?ModerationLogEntry
    {
        if ($undone === ModerationAction::PostHidden) {
            return $shown->postId === null ? null : $this->log->last(PostId::fromString($shown->postId), $undone);
        }

        return $shown->discussionId === null ? null : $this->log->last(DiscussionId::fromString($shown->discussionId), $undone);
    }
}
