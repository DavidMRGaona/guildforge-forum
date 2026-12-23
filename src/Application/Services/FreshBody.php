<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Exceptions\ForumActionDeniedException;
use Modules\Forum\Domain\Exceptions\InvalidDocumentException;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * A body is built before it is written, and it copies what it names: the name of whoever it
 * mentions, the words of whoever it quotes. Someone erased in between would come back with it
 * (forum#184). Asked first thing inside the transaction that writes the body, it holds those
 * accounts and brings the body up to date with the ones already anonymized.
 */
final readonly class FreshBody
{
    public function __construct(
        private AccountHoldsInterface $accounts,
        private PostRepositoryInterface $posts,
        private PostRenderer $renderer,
    ) {}

    /**
     * @param  string|null  $writerId  who writes it: nobody writes once erased
     *
     * @throws ForumActionDeniedException when the writer is anonymized
     * @throws InvalidDocumentException when it quotes words an erasure took away
     */
    public function settle(PostBody $body, ?string $writerId): PostBody
    {
        $references = DocumentReferences::of($body);
        $quoted = $references->quotedPostIds === [] ? [] : $this->posts->findMany(array_map(PostId::fromString(...), $references->quotedPostIds));

        $gone = $this->accounts->hold([
            $writerId,
            ...$references->mentionedAccountIds,
            ...array_map(static fn (Post $post): ?string => $post->authorId(), $quoted),
        ]);
        if ($gone === []) {
            return $body;
        }

        if ($writerId !== null && in_array(strtolower($writerId), $gone, true)) {
            throw ForumActionDeniedException::because('write once the account is erased');
        }

        $this->assertQuotesStillHold($body, array_values(array_filter($quoted, static fn (Post $post): bool => in_array($post->authorId(), $gone, true))));

        // The name of a mention is read again; the rolls are settled after this, with their own text
        return array_intersect($references->mentionedAccountIds, $gone) === []
            ? $body
            : new PostBody($body->document, $this->renderer->plainText($body->document, []));
    }

    /**
     * @param  list<Post>  $quoted  the quoted posts of anonymized accounts
     *
     * @throws InvalidDocumentException
     */
    private function assertQuotesStillHold(PostBody $body, array $quoted): void
    {
        if ($quoted === []) {
            return;
        }

        /** @var array<string, string|null> $originals what each still says; null for one that is gone since */
        $originals = array_fill_keys(array_map(static fn (Post $post): string => $post->id()->value, $quoted), null);
        // Read again now that the account is held: before, the erasure might not have been done yet
        foreach ($this->posts->findMany(array_map(static fn (Post $post): PostId => $post->id(), $quoted)) as $post) {
            $originals[$post->id()->value] = $post->body()->plainText;
        }

        foreach ($this->renderer->quotationsIn($body->document) as $quotation) {
            $postId = strtolower($quotation['postId']);
            if (! array_key_exists($postId, $originals)) {
                continue;
            }

            if ($originals[$postId] === null || ! QuotedWords::areIn($quotation['text'], $originals[$postId])) {
                throw InvalidDocumentException::because(InvalidDocumentException::INVALID_QUOTE, '', 'A quotation does not match the quoted post');
            }
        }
    }
}
