<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
use Modules\Forum\Application\Contracts\DiscussionCarryOverInterface;
use Modules\Forum\Application\Contracts\ForumCountersInterface;
use Modules\Forum\Application\Contracts\ForumLiveSignalsInterface;
use Modules\Forum\Application\Contracts\ForumNoticesInterface;
use Modules\Forum\Application\DTOs\PostsMovedDTO;
use Modules\Forum\Application\DTOs\SpeakerChoice;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Entities\PostRevision;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Exceptions\DiscussionNotFoundException;
use Modules\Forum\Domain\Exceptions\InvalidPostException;
use Modules\Forum\Domain\Exceptions\ModerationRefusedException;
use Modules\Forum\Domain\Exceptions\PostNotFoundException;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostReferenceRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRevisionRepositoryInterface;
use Modules\Forum\Domain\Repositories\RedirectRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\DiscussionTitle;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Domain\ValueObjects\PostNumber;
use RuntimeException;

/**
 * The only way discussions and posts are written. Each write runs in one transaction that locks
 * the categories involved (in id order) and then the discussion, gives out post numbers under
 * that lock and refreshes the counters before committing, so two people replying at once never
 * share a number or leave a count behind.
 *
 * Who may write what is decided before calling it (the forum's access rules); this class only
 * keeps the records consistent. Every post that gets its number (and every edit of a published
 * post) is handed to the notices, which run once the write commits, and open pages hear about
 * every change in real time (ForumLiveSignalsInterface).
 */
final readonly class ForumWriter
{
    /** Deadlocks are retried by the transaction this many times */
    private const int ATTEMPTS = 3;

    /** Starting a discussion is retried this many times when its public number was taken */
    private const int NUMBER_ATTEMPTS = 5;

    public function __construct(
        private CategoryRepositoryInterface $categories,
        private DiscussionRepositoryInterface $discussions,
        private PostRepositoryInterface $posts,
        private ForumCountersInterface $counters,
        private PostRevisionRepositoryInterface $revisions,
        private ForumNoticesInterface $notices,
        private PostRolls $rolls,
        private RedirectRepositoryInterface $redirects,
        private DiscussionCarryOverInterface $carryOver,
        private CharacterRepositoryInterface $characters,
        private ForumLiveSignalsInterface $live,
        private PostReferenceRepositoryInterface $references,
        private FreshBody $fresh,
        private AccountHoldsInterface $accounts,
        private PostRenderer $renderer,
        private PostUploads $uploads,
    ) {}

    /**
     * Saves a new discussion with its first post, number 1 unless it awaits approval (then the
     * discussion waits with it: only its author and moderators see it). The post is dated when
     * the discussion started. The discussion gets the next public number; should
     * another discussion take it at the same moment, the whole write is tried again with the
     * following one. The character it speaks as (if any) was checked before.
     */
    public function startDiscussion(Discussion $discussion, PostId $firstPostId, PostBody $body, bool $needsApproval, ?CharacterId $characterId = null): Post
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $post = DB::transaction(function () use ($discussion, $firstPostId, $body, $needsApproval, $characterId): Post {
                    $body = $this->fresh->settle($body, $discussion->authorId());
                    $this->categories->lockForWrite($discussion->categoryId());

                    // Numbered on a copy: a failed attempt leaves the caller's discussion as it was
                    $numbered = clone $discussion;
                    if ($needsApproval) {
                        $numbered->awaitApproval();
                    }
                    if ($numbered->number() === null) {
                        $numbered->numberAs($this->discussions->nextNumber());
                    }
                    $this->discussions->save($numbered);
                    $discussion->numberAs((int) $numbered->number());
                    if ($needsApproval) {
                        $discussion->awaitApproval();
                    }

                    $rolled = $this->rolls->settle($firstPostId, $body, editing: false, at: $discussion->createdAt(), rolledBy: $discussion->authorId());
                    $post = $needsApproval
                        ? Post::submitForApproval($firstPostId, $discussion->id(), $discussion->authorId(), $rolled->body, $discussion->createdAt(), $characterId)
                        : Post::publish($firstPostId, $discussion->id(), PostNumber::first(), $discussion->authorId(), $rolled->body, $discussion->createdAt(), $characterId);
                    $this->posts->save($post);
                    $this->indexReferences($post);
                    $this->rolls->store($rolled);

                    $this->refresh($discussion->id(), [$discussion->categoryId()]);

                    return $post;
                }, self::ATTEMPTS);

                return $this->announced($post);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= self::NUMBER_ATTEMPTS || $this->discussions->find($discussion->id()) instanceof Discussion) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Adds a post to the discussion with the next number, or without one while it awaits
     * approval. The character it speaks as (if any) was checked before.
     *
     * @throws DiscussionNotFoundException
     */
    public function reply(DiscussionId $discussionId, PostId $postId, ?string $authorId, PostBody $body, DateTimeImmutable $at, bool $needsApproval, ?CharacterId $characterId = null): Post
    {
        return $this->withTargetsTold($this->announced(DB::transaction(function () use ($discussionId, $postId, $authorId, $body, $at, $needsApproval, $characterId): Post {
            $body = $this->fresh->settle($body, $authorId);
            $discussion = $this->lockDiscussion($discussionId);

            $rolled = $this->rolls->settle($postId, $body, editing: false, at: $at, rolledBy: $authorId);
            $post = $needsApproval
                ? Post::submitForApproval($postId, $discussionId, $authorId, $rolled->body, $at, $characterId)
                : Post::publish($postId, $discussionId, $this->nextNumber($discussionId), $authorId, $rolled->body, $at, $characterId);
            $this->posts->save($post);
            $this->indexReferences($post);
            $this->rolls->store($rolled);

            $this->refresh($discussionId, [$discussion->categoryId()]);

            return $post;
        }, self::ATTEMPTS)));
    }

    /**
     * Publishes a post that awaited approval with the next number at the time of approval, so
     * it reads after whatever was published while it waited and counts as new activity. In a
     * discussion that waited for its first post, the discussion is approved with it.
     *
     * @throws PostNotFoundException
     * @throws InvalidPostException unless it awaits approval
     */
    public function approvePost(PostId $postId, DateTimeImmutable $at): Post
    {
        return $this->withTargetsTold($this->announced(DB::transaction(function () use ($postId, $at): Post {
            $discussion = $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            $post->approve($this->nextNumber($discussion->id()), $at);
            $this->posts->save($post);

            if ($discussion->isAwaitingApproval()) {
                $discussion->approve();
                $this->discussions->save($discussion);
            }

            $this->refresh($discussion->id(), [$discussion->categoryId()]);

            return $post;
        }, self::ATTEMPTS)));
    }

    /**
     * Changes a post as it is under the lock: the change runs on the post read again inside the
     * transaction, so two moderators at once never undo each other.
     *
     * @param  Closure(Post): void  $change
     *
     * @throws PostNotFoundException
     */
    public function changePost(PostId $postId, Closure $change): Post
    {
        return DB::transaction(function () use ($postId, $change): Post {
            $discussion = $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            $change($post);
            $this->posts->save($post);
            $this->forgetIfWithdrawn($post);

            $this->refresh($discussion->id(), [$discussion->categoryId()]);
            $this->live->postChanged($post);
            $this->tellTargets($post);

            return $post;
        }, self::ATTEMPTS);
    }

    /**
     * Saves a change to a post already written (an edit, hiding, restoring, its author deleting
     * it). Approving goes through approvePost(), which gives out the number.
     *
     * @throws DiscussionNotFoundException
     */
    public function savePost(Post $post): void
    {
        DB::transaction(function () use ($post): void {
            $discussion = $this->lockDiscussion($post->discussionId());

            $this->posts->save($post);
            $this->forgetIfWithdrawn($post);

            $this->refresh($discussion->id(), [$discussion->categoryId()]);
            $this->live->postChanged($post);
            $this->tellTargets($post);
        }, self::ATTEMPTS);
    }

    /**
     * Replaces what a post says, first keeping what it said as its next revision. The post is
     * read again under the lock, so two edits at once keep both versions. A body that holds the
     * same document, said as the same character, changes nothing.
     *
     * @param  string|null  $editorId  who edits it: its author, or a moderator
     * @param  SpeakerChoice|null  $speaker  who it speaks as from now on (checked before); null keeps it
     * @param  string|null  $basedOn  the fingerprint of the body the editor opened. Asked for in the posts of an erased account, where an old form would give back what the erasure took away (forum#184)
     *
     * @throws PostNotFoundException
     * @throws InvalidPostException once its author deleted it
     * @throws ModerationRefusedException when the author was erased and the editor opened another version
     */
    public function editPost(PostId $postId, PostBody $body, ?string $editorId, DateTimeImmutable $at, ?SpeakerChoice $speaker = null, ?string $basedOn = null): Post
    {
        $replaced = null;
        $pointedAt = [];
        $post = DB::transaction(function () use ($postId, $body, $editorId, $at, $speaker, $basedOn, &$replaced, &$pointedAt): Post {
            $body = $this->fresh->settle($body, $editorId, $postId);
            $authorErased = $this->accounts->hold([$this->posts->findOrFail($postId)->authorId()]) !== [];
            $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            if ($authorErased && $basedOn !== $post->body()->fingerprint()) {
                throw ModerationRefusedException::postChanged($postId->value);
            }
            $characterId = $speaker instanceof SpeakerChoice && ! $speaker->keep ? $speaker->characterId : $post->characterId();
            // Its rolls first: the ones it already has are kept, new ones are thrown once
            $rolled = $this->rolls->settle($postId, $body, editing: true, at: $at, rolledBy: $editorId);
            if ($post->body()->sameDocumentAs($rolled->body) && $post->speaksAs($characterId)) {
                return $post;
            }

            $replaced = $post->body();
            $replacedCharacter = $post->characterId();
            $post->edit($rolled->body, $at, $characterId);

            $this->revisions->save(new PostRevision($postId, $this->revisions->nextNumber($postId), $replaced, $editorId, $at, $replacedCharacter));
            $this->posts->save($post);
            $pointedAt = $this->indexReferences($post);
            $this->rolls->store($rolled);

            return $post;
        }, self::ATTEMPTS);

        if ($replaced instanceof PostBody) {
            $this->live->postChanged($post);
            // What it no longer points at loses a reply too
            $this->tellTargets($post, $pointedAt);
        }

        // Only who the edit newly mentions or quotes hears about it
        if ($replaced instanceof PostBody && $post->isVisible()) {
            $this->notices->postEdited($postId, $replaced);
        }

        return $post;
    }

    /**
     * Writes the plain text of a post again from its document and its rolls, as they are under the
     * lock, once the change is made (a roll revealed). The post is not edited: no version, no edit mark.
     *
     * @param  Closure(): void  $change
     *
     * @throws PostNotFoundException
     */
    public function changePlainText(PostId $postId, Closure $change): Post
    {
        return DB::transaction(function () use ($postId, $change): Post {
            // Whoever it mentions is held first, so the names read below are the ones that stay
            $this->accounts->hold(DocumentReferences::of($this->posts->findOrFail($postId)->body())->mentionedAccountIds);
            $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $change();
            $post = $this->posts->findOrFail($postId);
            $this->posts->replacePlainText($postId, $this->renderer->plainText($post->body()->document, $this->rolls->shownIn($postId)));
            $this->live->postChanged($post);

            return $this->posts->findOrFail($postId);
        }, self::ATTEMPTS);
    }

    /**
     * Deletes a post on its author's behalf: it keeps its number, and its body and revisions
     * stay for moderators until they are purged. Readers see a placeholder in its place.
     *
     * @throws PostNotFoundException
     * @throws InvalidPostException unless it is visible or hidden
     */
    public function deletePostByAuthor(PostId $postId, DateTimeImmutable $at): Post
    {
        return DB::transaction(function () use ($postId, $at): Post {
            $discussion = $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            $post->deleteByAuthor($at);
            $this->posts->save($post);
            $this->forgetIfWithdrawn($post);

            $this->refresh($discussion->id(), [$discussion->categoryId()]);
            $this->live->postChanged($post);
            $this->tellTargets($post);

            return $post;
        }, self::ATTEMPTS);
    }

    /**
     * Empties a post its author deleted and drops its revisions, so nothing it said is kept
     * (its rolls go and its images are let go of). Only its place in the numbering is left.
     *
     * @throws PostNotFoundException
     * @throws InvalidPostException unless its author deleted it
     */
    public function purgeDeletedPost(PostId $postId, DateTimeImmutable $at): Post
    {
        return DB::transaction(function () use ($postId, $at): Post {
            // Erasing its author changes its earlier versions before it wants the discussion (forum#202)
            $this->accounts->hold([$this->posts->findOrFail($postId)->authorId()]);
            $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            $images = $this->imagesOf($post);
            $post->purgeContent($at);
            $this->revisions->deleteOfPost($postId);
            $this->rolls->forget($postId);
            $this->posts->save($post);
            $this->forgetIfWithdrawn($post);
            $this->indexReferences($post);
            $this->live->postChanged($post);
            $this->uploads->release($images);

            return $post;
        }, self::ATTEMPTS);
    }

    /**
     * Empties a post for good on moderation's behalf, whether readers see it or not: its words, its
     * earlier versions, its rolls and its images. Its place in the numbering is left, as in a post
     * its author deleted.
     *
     * @throws PostNotFoundException
     * @throws InvalidPostException while it awaits approval, or once it is empty
     */
    public function emptyPost(PostId $postId, DateTimeImmutable $at): Post
    {
        return DB::transaction(function () use ($postId, $at): Post {
            $discussion = $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            $images = $this->imagesOf($post);
            $pointedAt = $this->references->targetsOf($postId);

            $post->emptyByModeration($at);
            $this->revisions->deleteOfPost($postId);
            $this->rolls->forget($postId);
            $this->posts->save($post);
            $this->forgetIfWithdrawn($post);
            $this->indexReferences($post);

            $this->refresh($discussion->id(), [$discussion->categoryId()]);
            $this->live->postChanged($post);
            $this->tellTargets($post, $pointedAt);
            $this->uploads->release($images);

            return $post;
        }, self::ATTEMPTS);
    }

    /**
     * Removes a post that never got a number (a moderator rejected it or its author withdrew
     * it). A numbered post is hidden or deleted instead: removing it would leave a gap.
     *
     * @throws PostNotFoundException
     * @throws InvalidPostException when the post has a number
     */
    public function discardPendingPost(PostId $postId): void
    {
        DB::transaction(function () use ($postId): void {
            $discussion = $this->lockDiscussion($this->posts->findOrFail($postId)->discussionId());

            $post = $this->posts->findOrFail($postId);
            if ($post->status() !== PostStatus::Pending) {
                throw InvalidPostException::notPending($postId->value);
            }

            $this->posts->delete($postId);

            $this->refresh($discussion->id(), [$discussion->categoryId()]);
        }, self::ATTEMPTS);
    }

    /**
     * Changes a discussion as it is under the lock (pinning, closing, renaming, moving…): the
     * change runs on the discussion read again inside the transaction, so two moderators at once
     * never undo each other. A move needs the category it goes to, locked with the one it leaves
     * (in id order); both are refreshed.
     *
     * @param  Closure(Discussion): void  $change
     *
     * @throws DiscussionNotFoundException
     */
    public function changeDiscussion(DiscussionId $discussionId, Closure $change, ?CategoryId $moveTo = null): Discussion
    {
        return DB::transaction(function () use ($discussionId, $change, $moveTo): Discussion {
            $stored = $this->discussions->findOrFail($discussionId);
            $categories = $this->lockCategories($moveTo instanceof CategoryId ? [$stored->categoryId(), $moveTo] : [$stored->categoryId()]);
            $discussion = $this->discussions->findForUpdate($discussionId);

            // Moved by someone else since it was read: that category changes too
            if (! in_array($discussion->categoryId()->value, array_map(static fn (CategoryId $id): string => $id->value, $categories), true)) {
                $this->categories->lockForWrite($discussion->categoryId());
                $categories[] = $discussion->categoryId();
            }

            $wasHidden = $discussion->isHidden();
            $change($discussion);
            $this->discussions->save($discussion);
            $this->forgetIfHidden($discussion, $wasHidden);

            $this->refresh($discussionId, $categories);
            $this->live->discussionChanged($discussionId);

            return $discussion;
        }, self::ATTEMPTS);
    }

    /**
     * Saves a change to a discussion (title, state, category). Moving it refreshes the
     * category it leaves and the one it joins.
     *
     * @throws DiscussionNotFoundException
     */
    public function saveDiscussion(Discussion $discussion): void
    {
        DB::transaction(function () use ($discussion): void {
            $stored = $this->discussions->findOrFail($discussion->id());
            $categories = $this->lockCategories([$stored->categoryId(), $discussion->categoryId()]);
            $locked = $this->discussions->findForUpdate($discussion->id());

            // Moved by someone else since it was read: that category changes too
            if (! $locked->categoryId()->equals($stored->categoryId())) {
                $this->categories->lockForWrite($locked->categoryId());
                $categories[] = $locked->categoryId();
            }

            $this->discussions->save($discussion);
            $this->forgetIfHidden($discussion, $locked->isHidden());

            $this->refresh($discussion->id(), $categories);
            $this->live->discussionChanged($discussion->id());
        }, self::ATTEMPTS);
    }

    /**
     * Deletes the discussion with every post in it.
     *
     * @return Discussion the discussion as it was when it went
     *
     * @throws DiscussionNotFoundException
     */
    public function deleteDiscussion(DiscussionId $discussionId): Discussion
    {
        $deleted = DB::transaction(function () use ($discussionId): Discussion {
            $this->accounts->holdEverybodyIn($discussionId);
            $discussion = $this->lockDiscussion($discussionId);

            // The notice that it was opened is about its category, so forgetDiscussion() leaves it
            $this->notices->forgetPosts($this->posts->idsIn($discussionId));
            $this->discussions->delete($discussionId);

            $this->counters->refreshCategory($discussion->categoryId());

            return $discussion;
        }, self::ATTEMPTS);

        $this->notices->forgetDiscussion($discussionId);
        $this->live->discussionChanged($discussionId);

        return $deleted;
    }

    /**
     * Moves every discussion of one category into another (before deleting it), refreshing both.
     */
    public function moveAllDiscussions(CategoryId $from, CategoryId $to): void
    {
        DB::transaction(function () use ($from, $to): void {
            $categories = $this->lockCategories([$from, $to]);

            $this->discussions->moveAllToCategory($from, $to);

            foreach ($categories as $categoryId) {
                $this->counters->refreshCategory($categoryId);
            }
        }, self::ATTEMPTS);
    }

    /**
     * Moves numbered posts of a discussion (never its first) into a new discussion, numbered
     * from 1 in their order. The original keeps its numbers with gaps where they left, which it
     * never gives out again; each old number leads to the post's new place. The new discussion
     * is started by whoever wrote the first post it holds, when that post was published, takes
     * the original's topics, its follows and its reads, and is announced to nobody: nothing in it
     * is new. Holds that person's account, locks both categories (in id order) and then the original.
     *
     * @param  list<int>  $numbers
     *
     * @throws DiscussionNotFoundException
     * @throws ModerationRefusedException when a number is not a numbered post after the first
     */
    public function splitDiscussion(DiscussionId $fromId, array $numbers, CategoryId $categoryId, DiscussionTitle $title, DateTimeImmutable $at): PostsMovedDTO
    {
        $newId = DiscussionId::generate();

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($fromId, $numbers, $categoryId, $title, $at, $newId): PostsMovedDTO {
                    // It becomes theirs, with a title that may name them: never while they are being erased (forum#202)
                    $this->accounts->hold([($this->posts->withNumbers($fromId, $numbers)[0] ?? null)?->authorId()]);
                    $stored = $this->discussions->findOrFail($fromId);
                    $categories = $this->lockCategories([$stored->categoryId(), $categoryId]);
                    $from = $this->discussions->findForUpdate($fromId);
                    if (! $from->categoryId()->equals($stored->categoryId())) {
                        $this->categories->lockForWrite($from->categoryId());
                        $categories[] = $from->categoryId();
                    }

                    $posts = $this->posts->withNumbers($fromId, $numbers);
                    if ($numbers === [] || count($posts) !== count(array_unique($numbers)) || count($posts) !== count($numbers) || in_array(1, $numbers, true)) {
                        throw ModerationRefusedException::splitSelection();
                    }

                    $first = $posts[0];
                    // The author of a discussion is always shown: a shared character's post cannot open one
                    if ($first->characterId() instanceof CharacterId && ($this->characters->find($first->characterId())?->isNpc() ?? false)) {
                        throw ModerationRefusedException::splitSharedCharacter();
                    }

                    $new = Discussion::start($newId, $categoryId, $first->authorId(), $title, $first->publishedAt() ?? $first->createdAt());
                    $new->numberAs($this->discussions->nextNumber());
                    $this->discussions->save($new);
                    $this->discussions->replaceTopics($newId, $this->discussions->topicsOf($fromId));

                    $moved = [];
                    $map = [];
                    $number = PostNumber::first();
                    foreach ($posts as $post) {
                        $old = (int) $post->number()?->value;
                        $post->moveTo($newId, $number);
                        $this->posts->save($post);
                        $moved[$old] = $post->id();
                        $map[$old] = $number->value;
                        $number = $number->next();
                    }

                    $this->redirects->recordMovedPosts($fromId, $moved, $at);
                    $this->carryOver->afterSplit($fromId, $newId, $map, $at);

                    $this->counters->refreshDiscussion($fromId);
                    $this->refresh($newId, $categories);
                    $this->live->discussionChanged($fromId);

                    return new PostsMovedDTO($new, $map, $from);
                }, self::ATTEMPTS);
            } catch (UniqueConstraintViolationException $exception) {
                // Another discussion took the number meanwhile: tried again with the next one
                if ($attempt >= self::NUMBER_ATTEMPTS || $this->discussions->find($newId) instanceof Discussion) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Merges a discussion into another: its numbered posts are appended after the other's
     * last number, in the order they were published, and its posts awaiting approval go on
     * waiting there. The merged discussion goes; its number and each of its posts' lead to
     * their new place, and its reads and follows carry over. Locks both categories and then
     * both discussions, each kind in id order, so two merges never wait on each other. Before them, whoever
     * has something in the merged one.
     *
     * @throws DiscussionNotFoundException
     */
    public function mergeDiscussion(DiscussionId $absorbedId, DiscussionId $intoId, DateTimeImmutable $at): PostsMovedDTO
    {
        return DB::transaction(function () use ($absorbedId, $intoId, $at): PostsMovedDTO {
            $this->accounts->holdEverybodyIn($absorbedId);
            [$absorbed, $into, $categories] = $this->lockPair($absorbedId, $intoId);

            $intoHighest = $this->posts->highestNumber($intoId)->value ?? 0;
            $number = $this->nextNumber($intoId);

            $all = $this->posts->inDiscussion($absorbedId);
            $numbered = array_values(array_filter($all, static fn (Post $post): bool => $post->number() instanceof PostNumber));
            $pending = array_values(array_filter($all, static fn (Post $post): bool => ! $post->number() instanceof PostNumber));
            usort($numbered, static fn (Post $a, Post $b): int => [$a->publishedAt(), $a->number()?->value] <=> [$b->publishedAt(), $b->number()?->value]);

            $moved = [];
            $map = [];
            foreach ($numbered as $post) {
                $old = (int) $post->number()?->value;
                $post->moveTo($intoId, $number);
                $this->posts->save($post);
                $moved[$old] = $post->id();
                $map[$old] = $number->value;
                $number = $number->next();
            }
            foreach ($pending as $post) {
                $post->moveTo($intoId, null);
                $this->posts->save($post);
            }
            // Joined to a hidden one, its posts are hidden with it
            if ($into->isHidden()) {
                $this->notices->forgetPosts(array_map(static fn (Post $post): PostId => $post->id(), $all));
            }

            $this->redirects->recordMovedPosts($absorbedId, $moved, $at);
            $this->carryOver->afterMerge($absorbedId, $intoId, $map, $intoHighest, $at);
            $this->redirects->recordMergedDiscussion((int) $absorbed->number(), $absorbedId, $intoId, $at);
            $this->discussions->delete($absorbedId);

            $this->refresh($intoId, $categories);
            // The merged one's pages learn where it went; the other's ask for the posts it gained
            $this->live->discussionChanged($absorbedId);
            $this->live->discussionChanged($intoId);

            return new PostsMovedDTO($into, $map, $absorbed, count($pending));
        }, self::ATTEMPTS);
    }

    /**
     * Writes what the post's body points at (by «#N» and by quoting), replacing what it pointed
     * at before.
     *
     * @return list<string> the posts it pointed at before
     */
    private function indexReferences(Post $post): array
    {
        $before = $this->references->targetsOf($post->id());
        $found = DocumentReferences::of($post->body());
        $this->references->replaceFor($post->id(), $found->referencedPostIds, $found->quotedPostIds);

        return $before;
    }

    /**
     * Tells the open pages of the posts this one points at in its discussion that their reply
     * count may have changed (also those it pointed at until now). Pages of other discussions
     * are not told: they learn it when they are read again.
     *
     * @param  list<string>  $alsoPointedAt
     */
    private function tellTargets(Post $post, array $alsoPointedAt = []): void
    {
        $ids = array_values(array_unique([...$this->references->targetsOf($post->id()), ...$alsoPointedAt]));
        if ($ids === []) {
            return;
        }

        foreach ($this->posts->findMany(array_map(PostId::fromString(...), $ids)) as $target) {
            if ($target->discussionId()->value === $post->discussionId()->value && $target->number() instanceof PostNumber && $target->id()->value !== $post->id()->value) {
                $this->live->postChanged($target);
            }
        }
    }

    private function withTargetsTold(Post $post): Post
    {
        $this->tellTargets($post);

        return $post;
    }

    /**
     * Hands a post that got its number to the notices; one awaiting approval waits for it.
     */
    private function announced(Post $post): Post
    {
        if ($post->isVisible()) {
            $this->notices->postPublished($post->id());
            $this->live->postPublished($post);
        }

        return $post;
    }

    /**
     * A post readers do not see takes its notices with it: they show what it said. Asked for each time
     * it is written so, since a notice on its way may have been stored after the last one (forum#197).
     */
    private function forgetIfWithdrawn(Post $post): void
    {
        if (! $post->isVisible()) {
            $this->notices->forgetPosts([$post->id()]);
        }
    }

    /**
     * The same for every post of a discussion that is hidden now and was not before.
     */
    private function forgetIfHidden(Discussion $discussion, bool $wasHidden): void
    {
        if ($discussion->isHidden() && ! $wasHidden) {
            $this->notices->forgetPosts($this->posts->idsIn($discussion->id()));
        }
    }

    /**
     * Every image uploaded for a post, in what it says now and in its earlier versions.
     *
     * @return list<string>
     */
    private function imagesOf(Post $post): array
    {
        $images = $this->uploads->in($post->body()->document);
        foreach ($this->revisions->ofPost($post->id()) as $revision) {
            $images = [...$images, ...$this->uploads->in($revision->body->document)];
        }

        return $images;
    }

    /**
     * Locks the discussion's category and then the discussion. Should another write move it
     * between reading its category and locking it, the new category is locked too.
     *
     * Public for whoever has to read something while nobody writes in it, always in a transaction of
     * theirs: nobody locks a discussion alone and its category afterwards, or two would wait for each other.
     *
     * @throws DiscussionNotFoundException
     */
    public function lockDiscussion(DiscussionId $discussionId): Discussion
    {
        $categoryId = $this->discussions->findOrFail($discussionId)->categoryId();

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $this->categories->lockForWrite($categoryId);
            $discussion = $this->discussions->findForUpdate($discussionId);

            if ($discussion->categoryId()->equals($categoryId)) {
                return $discussion;
            }

            $categoryId = $discussion->categoryId();
        }

        throw new RuntimeException("Discussion {$discussionId->value} kept moving between categories while it was being written.");
    }

    /**
     * Locks the categories of both discussions (in id order) and then both discussions (in id
     * order). Should another write move one of them between reading its category and locking
     * it, everything is locked again with the new categories.
     *
     * @return array{Discussion, Discussion, list<CategoryId>}
     *
     * @throws DiscussionNotFoundException
     */
    private function lockPair(DiscussionId $firstId, DiscussionId $secondId): array
    {
        $first = $this->discussions->findOrFail($firstId);
        $second = $this->discussions->findOrFail($secondId);

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $categories = $this->lockCategories([$first->categoryId(), $second->categoryId()]);

            $ids = [$firstId->value => $firstId, $secondId->value => $secondId];
            ksort($ids, SORT_STRING);
            $locked = [];
            foreach ($ids as $value => $id) {
                $locked[$value] = $this->discussions->findForUpdate($id);
            }

            $lockedFirst = $locked[$firstId->value];
            $lockedSecond = $locked[$secondId->value];
            if ($lockedFirst->categoryId()->equals($first->categoryId()) && $lockedSecond->categoryId()->equals($second->categoryId())) {
                return [$lockedFirst, $lockedSecond, $categories];
            }

            [$first, $second] = [$lockedFirst, $lockedSecond];
        }

        throw new RuntimeException("Discussions {$firstId->value} and {$secondId->value} kept moving between categories while they were being merged.");
    }

    /**
     * @param  list<CategoryId>  $ids
     * @return list<CategoryId> the distinct ids, locked in id order so two writes never wait on each other
     */
    private function lockCategories(array $ids): array
    {
        $distinct = [];
        foreach ($ids as $id) {
            $distinct[$id->value] = $id;
        }
        ksort($distinct, SORT_STRING);

        foreach ($distinct as $id) {
            $this->categories->lockForWrite($id);
        }

        return array_values($distinct);
    }

    /**
     * The number after the highest one the discussion ever gave out, including those of posts
     * that moderation moved away: their old address leads to their new place.
     */
    private function nextNumber(DiscussionId $discussionId): PostNumber
    {
        $highest = max($this->posts->highestNumber($discussionId)->value ?? 0, $this->redirects->highestMovedNumber($discussionId) ?? 0);

        return $highest === 0 ? PostNumber::first() : new PostNumber($highest + 1);
    }

    /**
     * @param  list<CategoryId>  $categoryIds
     */
    private function refresh(DiscussionId $discussionId, array $categoryIds): void
    {
        $this->counters->refreshDiscussion($discussionId);

        foreach ($categoryIds as $categoryId) {
            $this->counters->refreshCategory($categoryId);
        }
    }
}
