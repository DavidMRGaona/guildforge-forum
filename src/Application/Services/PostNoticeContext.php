<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\ForumUrlsInterface;
use Modules\Forum\Application\Contracts\OwnNamesInterface;
use Modules\Forum\Application\DTOs\NoticeTitleDTO;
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
 * (forum#198). One erased later is still declared, and the core does not keep the notice. So is whoever names
 * themselves: in the title of their discussion, or in what they write as a character (forum#202).
 *
 * A quotation is a copy: the names in it are plain text and stay when somebody is erased. So whoever
 * the quoted posts mention counts too, and when one of them is erased already, or it cannot be told
 * whom a quoted post mentioned, the excerpt goes without the quotations.
 */
final readonly class PostNoticeContext
{
    public const int EXCERPT_LENGTH = 200;

    /** How many quotations inside one another are followed; past them, it cannot be told whom they name */
    private const int QUOTED_DEPTH = 5;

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
        private NoticeTitles $titles,
        private OwnNamesInterface $names,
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
        $quoted = $post instanceof Post ? $this->mentionedInQuotes($post) : [];
        $erased = $this->accounts->anonymizedAmong([...$mentioned, ...($quoted ?? []), ...($post?->authorId() === null ? [] : [$post->authorId()])]);
        $isAuthor = $this->names->of($post?->authorId());
        // It may have been read before an erasure ended, with what was taken out of it
        $post = $post instanceof Post ? $this->posts->find($postId) : null;
        $number = $post?->number()?->value;
        if (! $post instanceof Post || ! $post->isVisible() || $number === null) {
            return null;
        }

        $title = $this->titles->of($post->discussionId());
        $discussion = $title?->discussion;
        $category = $discussion instanceof Discussion ? $this->categories->find($discussion->categoryId()) : null;
        if (! $title instanceof NoticeTitleDTO || ! $discussion instanceof Discussion || ! $category instanceof Category || ! $this->access->canRead($notifiable, $discussion)) {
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

        $withQuotes = $quoted !== null && array_intersect($quoted, $erased) === [];
        $text = $withQuotes ? ($this->renderer->textsNow([$post])[$postId->value] ?? '') : $this->renderer->textWithoutQuotes($post);

        $name = match (true) {
            $shared instanceof Character => $shared->name(),
            $unnamed => $inCharacter->seenCharacter instanceof Character ? $inCharacter->name : null,
            default => $authorId === null ? null : ($this->accounts->namesOf([$authorId])[$authorId] ?? null),
        };
        $excerpt = Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), self::EXCERPT_LENGTH);
        // Whoever is not shown as the author is only declared when what is shown names them. In the whole text:
        // the excerpt may cut the name
        $anonymous = $shared instanceof Character || $unnamed;

        return new PostNoticeDTO(
            post: $post,
            discussion: $discussion,
            category: $category,
            recipientId: $recipientId,
            authorName: $name,
            excerpt: $excerpt,
            path: $this->urls->discussion($discussion, $number),
            url: $this->urls->discussion($discussion, $number, absolute: true),
            anonymousAuthor: $anonymous || in_array(strtolower((string) $authorId), $erased, true),
            mentionedAccountIds: [
                ...array_values(array_diff(array_unique([...$mentioned, ...($withQuotes ? $quoted : [])]), $erased)),
                ...($anonymous && $authorId !== null && $isAuthor($text) ? [$authorId] : []),
            ],
            titleNamesAuthor: $title->namesAuthor,
            namesItsAuthor: $anonymous && $isAuthor('', $name),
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

    /**
     * Whom the posts it quotes mention, and the ones those quote. Null when it cannot be told: one of
     * them is gone, was emptied or was edited after it was quoted (the copy may name somebody it no longer
     * mentions), or there are too many inside one another.
     *
     * @return list<string>|null
     */
    private function mentionedInQuotes(Post $post): ?array
    {
        $mentioned = [];
        $pending = DocumentReferences::of($post->body())->quotedPostIds;
        $quotedAt = $post->createdAt();
        for ($depth = 0; $pending !== []; $depth++) {
            $quoted = $depth < self::QUOTED_DEPTH ? $this->posts->findMany(array_map(PostId::fromString(...), $pending)) : [];
            if (count($quoted) !== count($pending)) {
                return null;
            }

            $inside = [];
            foreach ($quoted as $source) {
                if ($source->contentPurgedAt() instanceof DateTimeInterface || $source->editedAt() >= $quotedAt) {
                    return null;
                }
                $references = DocumentReferences::of($source->body());
                $mentioned = [...$mentioned, ...$references->mentionedAccountIds];
                $inside = [...$inside, ...$references->quotedPostIds];
            }
            // The earliest of them: what they quote was copied then, or later. One already looked at is looked
            // at again, since it may have been copied at another time
            $quotedAt = min(array_map(static fn (Post $source): DateTimeInterface => $source->createdAt(), $quoted));
            $pending = array_values(array_unique($inside));
        }

        return array_values(array_unique($mentioned));
    }

    private function discussionOf(Post $post): ?Discussion
    {
        return $this->discussions->find($post->discussionId());
    }
}
