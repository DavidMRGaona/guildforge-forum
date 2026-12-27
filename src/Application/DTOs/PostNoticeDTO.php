<?php

declare(strict_types=1);

namespace Modules\Forum\Application\DTOs;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;

/**
 * What a notice about a post shows, read when it is delivered: the post, where it is, who wrote
 * it (the character's name when it speaks as a shared one), a short excerpt and its address (a path of the site and the absolute one for mail).
 */
final readonly class PostNoticeDTO
{
    /**
     * A post, among what a notice of it says it is about: once readers no longer see the post, its notices
     * go (ForumNoticesInterface::forgetPosts()). Never ModerationDecisionDTO::POST, or what moderation
     * tells the author about the post would go with it.
     */
    public const string EXCERPT = 'forum.post-excerpt';

    public function __construct(
        public Post $post,
        public Discussion $discussion,
        public Category $category,
        public string $recipientId,
        public ?string $authorName,
        public string $excerpt,
        public string $path,
        public string $url,
        public bool $anonymousAuthor = false,
    ) {}

    /**
     * Who the notice is about, for grouping and muting: nobody when the post speaks as a shared
     * character (its author is not shown, and authorName is the character's).
     */
    public function actorId(): ?string
    {
        return $this->anonymousAuthor ? null : $this->post->authorId();
    }

    /**
     * What the notice is found by when it has to be forgotten, besides its actor.
     *
     * @return list<PersonReference>
     */
    public function namedPeople(): array
    {
        return [PersonReference::of(self::EXCERPT, $this->post->id()->value)];
    }
}
