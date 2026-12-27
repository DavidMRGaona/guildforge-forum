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
     * @param  PostId|null  $edited  the post it replaces, whose quotations stay while they say what is stored
     *
     * @throws ForumActionDeniedException when the writer is anonymized
     * @throws InvalidDocumentException when it quotes words an erasure took away
     */
    public function settle(PostBody $body, ?string $writerId, ?PostId $edited = null): PostBody
    {
        $references = DocumentReferences::of($body);
        $quoted = $references->quotedPostIds === [] ? [] : $this->posts->findMany(array_map(PostId::fromString(...), $references->quotedPostIds));

        $gone = $this->accounts->hold([
            $writerId,
            ...$references->mentionedAccountIds,
            ...array_map(static fn (Post $post): ?string => $post->authorId(), $quoted),
        ]);
        // Deleted since the body was built, maybe by the erasure of an account nobody can tell any more
        $missing = array_values(array_diff($references->quotedPostIds, array_map(static fn (Post $post): string => $post->id()->value, $quoted)));
        if ($gone === [] && $missing === []) {
            return $body;
        }

        if ($writerId !== null && in_array(strtolower($writerId), $gone, true)) {
            throw ForumActionDeniedException::because('write once the account is erased');
        }

        $ofGone = array_filter($quoted, static fn (Post $post): bool => in_array($post->authorId(), $gone, true));
        $this->assertQuotesStillHold($body, [...$missing, ...array_map(static fn (Post $post): string => $post->id()->value, array_values($ofGone))], $edited);

        // The name of a mention is read again; the rolls are settled after this, with their own text
        return array_intersect($references->mentionedAccountIds, $gone) === []
            ? $body
            : new PostBody($body->document, $this->renderer->plainText($body->document, []));
    }

    /**
     * What the edited post already quotes is read now too, once the accounts are held: the erasure
     * took what it had to out of it, so a quotation that says the same brings nothing back (forum#201).
     *
     * @param  list<string>  $quoted  the quoted posts of anonymized accounts and the ones that are gone
     *
     * @throws InvalidDocumentException
     */
    private function assertQuotesStillHold(PostBody $body, array $quoted, ?PostId $edited): void
    {
        if ($quoted === []) {
            return;
        }

        /** @var array<string, string|null> $originals what each still says; null for one that is gone */
        $originals = array_fill_keys($quoted, null);
        // Read again now that the account is held: before, the erasure might not have been done yet
        foreach ($this->renderer->textsNow($this->posts->findMany(array_map(PostId::fromString(...), $quoted))) as $postId => $text) {
            $originals[$postId] = $text;
        }

        $stored = $edited instanceof PostId ? $this->posts->find($edited) : null;
        $kept = new KeptQuotations($stored instanceof Post ? $this->renderer->quotationsIn($stored->body()->document) : []);

        foreach ($this->renderer->quotationsIn($body->document) as $quotation) {
            $postId = strtolower($quotation['postId']);
            if (! array_key_exists($postId, $originals)) {
                continue;
            }

            if ($originals[$postId] !== null && QuotedWords::areIn($quotation['text'], $originals[$postId])) {
                continue;
            }
            if (! $kept->take($quotation['postId'], $quotation['text'])) {
                throw InvalidDocumentException::because(InvalidDocumentException::INVALID_QUOTE, '', 'A quotation does not match the quoted post');
            }
        }
    }
}
