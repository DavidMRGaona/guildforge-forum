<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Events\ForumContentModerated;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;

/**
 * Announces, after the commit, what moderation took away and what it gives back (forum#222). A whole
 * discussion takes the posts of others with it: each person who wrote in it is told, once. Never whoever
 * did it. What is given back is told to whoever knew it was hidden (NotifyAuthorsOfModeration).
 */
final readonly class ModerationAnnouncer
{
    public function __construct(
        private PostRepositoryInterface $posts,
        private AccountDirectoryInterface $accounts,
        private ForumVisibility $visibility,
        private ImpersonationContextInterface $impersonation,
    ) {}

    /**
     * Whoever wrote something in the discussion that would go with it. Asked for before deleting it, with
     * the discussion held: nothing is left to ask afterwards. What moderation had hidden, or its author
     * deleted, was gone already.
     *
     * @return list<string>
     */
    public function writersIn(DiscussionId $id): array
    {
        return $this->posts->authorsIn($id, PostStatus::Visible, PostStatus::Pending);
    }

    /**
     * Who would be told if this person hid or deleted the discussion now: whoever started it, who reads the
     * reason, and how many others who wrote in it, who do not.
     *
     * @return array{starter: bool, writers: int}
     */
    public function peopleToTell(Authenticatable $moderator, Discussion $discussion): array
    {
        $people = $this->accounts->mentionable($this->others(ForumBrowser::accountId($moderator), [$discussion->authorId(), ...$this->writersIn($discussion->id())]));
        if (! $this->visibility->isOpen()) {
            $people = array_filter($people, fn (string $id): bool => $this->visibility->isVisibleTo($this->accounts->active($id)));
        }
        $starter = in_array(strtolower((string) $discussion->authorId()), $people, true);

        return ['starter' => $starter, 'writers' => count($people) - (int) $starter];
    }

    /**
     * @param  list<string>  $writers  whoever else wrote in the discussion, when it takes their posts too
     */
    public function announce(ModerationLogEntry $entry, array $writers = []): void
    {
        $takesAway = $entry->action->takesAway();
        $authors = $takesAway ? $this->others($entry->moderatorId, [$entry->subjectUserId, ...$writers]) : [];
        if (($takesAway ? $authors === [] : ! $entry->action->undoes() instanceof ModerationAction) || $this->impersonation->isActive()) {
            return;
        }

        $event = new ForumContentModerated($entry->id, $authors);
        DB::afterCommit(static fn () => event($event));
    }

    /**
     * @param  list<string|null>  $people
     * @return list<string> each once, without whoever moderates
     */
    private function others(?string $moderatorId, array $people): array
    {
        $people = array_unique(array_map(strtolower(...), array_filter($people, is_string(...))));

        return array_values(array_diff($people, [strtolower((string) $moderatorId)]));
    }
}
