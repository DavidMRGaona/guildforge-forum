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

    /**
     * A discussion, among what a notice says it is about: its title is written in the notice, so once
     * somebody's name is taken out of the title its notices go (ForumNoticesInterface::forgetTitles()).
     */
    public const string TITLE = 'forum.discussion-title';

    /**
     * @param  bool  $anonymousAuthor  whether authorName is nobody's account: a character's, or the generic one of an erased account
     * @param  list<string>  $mentionedAccountIds  whom the excerpt may name, erased accounts left out
     * @param  bool  $titleNamesAuthor  whether the title of the discussion names whoever started it
     * @param  bool  $namesItsAuthor  whether authorName is a character called as the account that wrote the post
     */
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
        public array $mentionedAccountIds = [],
        public bool $titleNamesAuthor = false,
        public bool $namesItsAuthor = false,
    ) {}

    /**
     * Who the notice is about, for grouping and muting: nobody when the post speaks as a shared
     * character (its author is not shown, and authorName is the character's), nor once its author is
     * erased: the text no longer names them, and with the account the core would not keep the notice.
     */
    public function actorId(): ?string
    {
        return $this->anonymousAuthor ? null : $this->post->authorId();
    }

    /**
     * What a notice with the excerpt is found by when it has to be forgotten, besides its actor: its
     * post, its discussion and everybody the post, or what it quotes, mentions, also past the end of the excerpt
     * (forum#198). The name of a character is not declared, since posts keep it too, unless it is its owner's own.
     *
     * @return list<PersonReference>
     */
    public function namedPeople(): array
    {
        return [...$this->namedInLine(), ...array_map(PersonReference::account(...), $this->mentionedAccountIds)];
    }

    /**
     * The same for a line of the digest, which has no excerpt: its post, the discussion whose title it says and
     * whoever that title, or the character that wrote the post, is called as.
     *
     * @return list<PersonReference>
     */
    public function namedInLine(): array
    {
        return [
            PersonReference::of(self::EXCERPT, $this->post->id()->value),
            ...(new NoticeTitleDTO($this->discussion, $this->titleNamesAuthor))->namedPeople(),
            ...($this->namesItsAuthor ? [PersonReference::account($this->post->authorId())] : []),
        ];
    }
}
