<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use App\Application\Services\SettingsServiceInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\ForumUrlsInterface;
use Modules\Forum\Application\DTOs\ModerationDecisionDTO;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\ModerationLogRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * What a moderation decision tells one person when its notice is delivered (forum#222), read from the
 * moderation log then. Nothing when it is no longer true (undone, or decided again since), when the reason
 * was not written for them or was taken away, or when the account cannot be reached.
 */
final readonly class ModerationDecisions
{
    /** The address the terms of the site name for this, and the one of its contact page */
    private const array REVIEW_ADDRESSES = ['legal_entity_email', 'contact_email'];

    public function __construct(
        private ModerationLogRepositoryInterface $log,
        private PostRepositoryInterface $posts,
        private NoticeTitles $titles,
        private CategoryRepositoryInterface $categories,
        private CategoryAccessPolicy $policy,
        private ForumAccessInterface $access,
        private AccountDirectoryInterface $accounts,
        private ForumUrlsInterface $urls,
        private SettingsServiceInterface $settings,
    ) {}

    public function for(object $person, string $entryId): ?ModerationDecisionDTO
    {
        $accountId = $person instanceof Authenticatable ? ForumBrowser::accountId($person) : null;
        if (! $person instanceof Authenticatable || $accountId === null || $this->accounts->mentionable([$accountId]) === []) {
            return null;
        }

        $entry = $this->log->find($entryId);
        if (! $entry instanceof ModerationLogEntry) {
            return null;
        }

        $post = $entry->postId === null ? null : $this->posts->find(PostId::fromString($entry->postId));
        // The post says where it is now: it may have moved since
        $discussionId = $post?->discussionId() ?? ($entry->discussionId === null ? null : DiscussionId::fromString($entry->discussionId));
        $read = $discussionId instanceof DiscussionId ? $this->titles->of($discussionId) : null;
        $discussion = $read?->discussion;
        if (! $this->stillHolds($entry, $post, $discussion)) {
            return null;
        }

        $isOwn = $entry->subjectUserId !== null && strtolower($entry->subjectUserId) === $accountId;
        // The reason is about whoever started the discussion: nobody else who wrote in it is given it
        $reason = $isOwn && $entry->action->takesAway() ? $entry->reasonForAuthor() : null;
        if ($isOwn && $entry->action->takesAway() && $reason === null) {
            return null;
        }
        $reads = $discussion instanceof Discussion && $this->access->canRead($person, $discussion);
        $number = $reads && $post instanceof Post ? $post->number()?->value : null;

        $title = $this->titleFor($person, $entry, $discussion);

        return new ModerationDecisionDTO(
            key: $this->key($entry, $isOwn),
            discussion: $title,
            reason: $reason,
            isGivenBack: ! $entry->action->takesAway(),
            isOwn: $isOwn,
            aboutId: $isOwn ? null : $entry->subjectUserId,
            postId: $entry->postId,
            path: $reads ? $this->urls->discussion($discussion, $number) : $this->urls->index(),
            url: $reads ? $this->urls->discussion($discussion, $number, absolute: true) : $this->urls->index(absolute: true),
            leadsToDiscussion: $reads,
            title: $title === null ? null : $read,
        );
    }

    /**
     * Where to ask for the decision to be looked at again: null when the site gives no address.
     */
    public function reviewAddress(): ?string
    {
        foreach (self::REVIEW_ADDRESSES as $key) {
            $address = trim((string) $this->settings->get($key, ''));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                return $address;
            }
        }

        return null;
    }

    private function stillHolds(ModerationLogEntry $entry, ?Post $post, ?Discussion $discussion): bool
    {
        return match ($entry->action) {
            ModerationAction::PostHidden => $entry->isForAuthor() && $post?->status() === PostStatus::Hidden && $this->isLast($entry, $post->id()),
            ModerationAction::PostShown => $post?->status() === PostStatus::Visible && $this->isLast($entry, $post->id()),
            ModerationAction::DiscussionHidden => $entry->isForAuthor() && $discussion?->isHidden() === true && $this->isLast($entry, $discussion->id()),
            ModerationAction::DiscussionShown => $discussion?->isHidden() === false && $this->isLast($entry, $discussion->id()),
            // Nothing brings these back
            ModerationAction::DiscussionDeleted, ModerationAction::PostRejected, ModerationAction::PostEmptied => $entry->isForAuthor(),
            default => false,
        };
    }

    private function isLast(ModerationLogEntry $entry, DiscussionId|PostId $about): bool
    {
        $last = $about instanceof PostId
            ? $this->log->last($about, ModerationAction::PostHidden, ModerationAction::PostShown)
            : $this->log->last($about, ModerationAction::DiscussionHidden, ModerationAction::DiscussionShown);

        return $last?->id === $entry->id;
    }

    /** Then whoever the entry is about started the discussion */
    private function isAboutTheDiscussion(ModerationLogEntry $entry): bool
    {
        return in_array($entry->action, [ModerationAction::DiscussionHidden, ModerationAction::DiscussionShown, ModerationAction::DiscussionDeleted], true)
            || ($entry->details['whole_discussion'] ?? false) === true;
    }

    private function key(ModerationLogEntry $entry, bool $isOwn): string
    {
        return match ($entry->action) {
            ModerationAction::DiscussionHidden, ModerationAction::DiscussionShown, ModerationAction::DiscussionDeleted => $entry->action->value.($isOwn ? '' : '_with_yours'),
            ModerationAction::PostRejected => ($entry->details['whole_discussion'] ?? false) === true ? 'discussion_rejected' : $entry->action->value,
            default => $entry->action->value,
        };
    }

    /**
     * The title as it is now, or as it was when the discussion went with the decision. Only for whoever
     * may see its category: somebody who left a private one learns nothing new about it. One of a discussion
     * that is gone is only said when the entry tells whose it was: it may name them (forum#202).
     */
    private function titleFor(Authenticatable $person, ModerationLogEntry $entry, ?Discussion $discussion): ?string
    {
        $categoryId = $discussion?->categoryId() ?? ($entry->categoryId === null ? null : CategoryId::fromString($entry->categoryId));
        $category = $categoryId instanceof CategoryId ? $this->categories->find($categoryId) : null;
        if (! $category instanceof Category || ! $this->policy->canView($person, $category)) {
            return null;
        }

        $title = $discussion?->title()->value ?? ($this->isAboutTheDiscussion($entry) ? $entry->details['discussion_title'] ?? null : null);

        return is_string($title) && $title !== '' ? $title : null;
    }
}
