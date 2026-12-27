<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\ForumUrlsInterface;
use Modules\Forum\Application\DTOs\PostNoticeDTO;
use Modules\Forum\Application\DTOs\PostWriterDTO;
use Modules\Forum\Application\DTOs\WriterNameDTO;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Character;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * Whether a notice about a post may still reach a person, checked when it is delivered (not
 * when it was queued, since access, the post and the account may change meanwhile): an account
 * that can be reached (neither deactivated, anonymized nor the system account), a post still
 * visible and a discussion the person may read now. Every answer fails closed.
 *
 * Which of the accounts it names are erased is asked before anything that may name them is read
 * (forum#198). One erased later is still declared, and the core does not keep the notice.
 */
final readonly class PostNoticeContext
{
    public const int EXCERPT_LENGTH = 200;

    public function __construct(
        private PostRepositoryInterface $posts,
        private DiscussionRepositoryInterface $discussions,
        private CategoryRepositoryInterface $categories,
        private ForumAccessInterface $access,
        private AccountDirectoryInterface $accounts,
        private ForumUrlsInterface $urls,
        private CharacterRepositoryInterface $characters,
        private CharacterWriterNames $writerNames,
        private PostRenderer $renderer,
    ) {}

    /**
     * What the notice shows, or null when it must not reach the person.
     */
    public function for(object $notifiable, PostId $postId): ?PostNoticeDTO
    {
        $recipientId = $notifiable instanceof Authenticatable ? ForumBrowser::accountId($notifiable) : null;
        if (! $notifiable instanceof Authenticatable || $recipientId === null || $this->accounts->mentionable([$recipientId]) === []) {
            return null;
        }

        $post = $this->posts->find($postId);
        $mentioned = $post instanceof Post ? DocumentReferences::of($post->body())->mentionedAccountIds : [];
        $erased = $this->accounts->anonymizedAmong([...$mentioned, ...($post?->authorId() === null ? [] : [$post->authorId()])]);
        if ($erased !== []) {
            // It may have been read before the erasure ended, with what was taken out of it
            $post = $this->posts->find($postId);
        }
        $number = $post?->number()?->value;
        if (! $post instanceof Post || ! $post->isVisible() || $number === null) {
            return null;
        }

        $discussion = $this->discussionOf($post);
        $category = $discussion instanceof Discussion ? $this->categories->find($discussion->categoryId()) : null;
        if (! $discussion instanceof Discussion || ! $category instanceof Category || ! $this->access->canRead($notifiable, $discussion)) {
            return null;
        }

        $authorId = $post->authorId();
        // A post that speaks as a shared character names it, never the account that wrote it
        $shared = $post->characterId() instanceof CharacterId ? $this->characters->find($post->characterId()) : null;
        $shared = $shared instanceof Character && $shared->isNpc() ? $shared : null;
        // As a personal character, never the account of someone without a public name (forum#139):
        // the character, or nobody in particular when the person may not see it
        $inCharacter = $shared instanceof Character ? null : ($this->writerNames->namesFor([new PostWriterDTO($authorId, $post->characterId()?->value, $post->spokeAsRemovedCharacter())], $notifiable)[0] ?? null);
        $unnamed = $inCharacter instanceof WriterNameDTO && ! $inCharacter->isPublicName;

        return new PostNoticeDTO(
            post: $post,
            discussion: $discussion,
            category: $category,
            recipientId: $recipientId,
            authorName: match (true) {
                $shared instanceof Character => $shared->name(),
                $unnamed => $inCharacter->seenCharacter instanceof Character ? $inCharacter->name : null,
                default => $authorId === null ? null : ($this->accounts->namesOf([$authorId])[$authorId] ?? null),
            },
            excerpt: Str::limit(trim((string) preg_replace('/\s+/u', ' ', $this->renderer->textsNow([$post])[$postId->value] ?? '')), self::EXCERPT_LENGTH),
            path: $this->urls->discussion($discussion, $number),
            url: $this->urls->discussion($discussion, $number, absolute: true),
            anonymousAuthor: $shared instanceof Character || $unnamed || in_array(strtolower((string) $authorId), $erased, true),
            mentionedAccountIds: array_values(array_diff($mentioned, $erased)),
        );
    }

    /**
     * The discussion a post is in, when both still exist.
     */
    public function discussionOfPost(PostId $postId): ?Discussion
    {
        $post = $this->posts->find($postId);

        return $post instanceof Post ? $this->discussionOf($post) : null;
    }

    private function discussionOf(Post $post): ?Discussion
    {
        return $this->discussions->find($post->discussionId());
    }
}
