<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Content\DocumentSchema;
use Modules\Forum\Application\Content\PostDocument;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Exceptions\InvalidDocumentException;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * Turns what the editor sent into a post body: the document checked against the schema, its
 * images from other sites allowed, its mentions pointing at accounts that may be mentioned, its
 * quotes at posts the author may read, and its plain text derived from it. Anything wrong is refused as it came.
 */
final readonly class PostBodyFactory
{
    public function __construct(
        private DocumentSchema $schema,
        private PostRenderer $renderer,
        private AccountDirectoryInterface $accounts,
        private PostRepositoryInterface $posts,
        private DiscussionRepositoryInterface $discussions,
        private ForumAccessInterface $access,
        private ExternalImageRules $externalImages,
        private EmbedRules $embeds,
        private PostReferenceLinker $references,
    ) {}

    /**
     * @param  PostBody|null  $previous  what the post said before, when it is an edit: images from other sites, quotations and references it already had are kept without checking them again
     * @param  DiscussionId|null  $discussionId  where the post is written, so «#N» there becomes a reference; null for a discussion's first post
     *
     * @throws InvalidDocumentException
     */
    public function fromInput(mixed $raw, Authenticatable $author, ?PostBody $previous = null, ?DiscussionId $discussionId = null): PostBody
    {
        // What is stored is the document with its numbers turned into references, checked again
        $document = $this->schema->validate($this->references->link($this->schema->validate($raw)->toArray(), $discussionId, $author));

        $this->externalImages->assertAllowed($document, $author, $previous);
        $this->embeds->assertAllowed($document, $previous);

        $mentioned = $document->mentionedAccountIds();
        if (array_diff($mentioned, $this->accounts->mentionable($mentioned)) !== []) {
            throw InvalidDocumentException::because(InvalidDocumentException::UNKNOWN_ACCOUNT, '', 'A mentioned account cannot be mentioned');
        }
        // A new mention paints the account's name: only accounts with a public name (an edit keeps
        // the mentions the post already had, whatever the account chose since)
        $kept = $previous instanceof PostBody ? $this->mentionsOf($previous) : [];
        $added = array_values(array_diff($mentioned, $kept));
        if (array_diff($added, $this->accounts->withPublicName($added)) !== []) {
            throw InvalidDocumentException::because(InvalidDocumentException::UNKNOWN_ACCOUNT, '', 'A mentioned account has no public name');
        }

        $this->assertQuotesHold($document, $author, $previous);
        $this->assertReferencesHold($document, $author, $previous);

        $text = $this->renderer->toText($document);
        if (mb_strlen($text) > PostBody::MAX_PLAIN_TEXT_LENGTH) {
            throw InvalidDocumentException::because(InvalidDocumentException::TOO_LONG, '', 'The post is too long');
        }

        return new PostBody($document->toArray(), $text);
    }

    /**
     * @return list<string>
     */
    private function mentionsOf(PostBody $body): array
    {
        try {
            return $this->schema->validate($body->document)->mentionedAccountIds();
        } catch (InvalidDocumentException) {
            return [];
        }
    }

    /**
     * Every quoted post exists, is visible and is in a discussion the author may read, and
     * every quotation holds words of that post: a quote shows who wrote the original, so it
     * cannot put words in someone else's mouth. Only letters and digits are compared, so
     * formatting and spacing do not matter. The quotations the post already had stay while they say
     * the same: the quoted post may be deleted or changed since, and that must not stop an edit.
     *
     * @throws InvalidDocumentException
     */
    private function assertQuotesHold(PostDocument $document, Authenticatable $author, ?PostBody $previous): void
    {
        $quotations = $this->renderer->quotations($document);
        if ($quotations === []) {
            return;
        }

        /** @var array<string, Post> $readable */
        $readable = [];
        foreach ($this->posts->findMany(array_map(PostId::fromString(...), $document->quotedPostIds())) as $post) {
            $discussion = $this->discussions->find($post->discussionId());
            if ($post->isVisible() && $discussion instanceof Discussion && $this->access->canRead($author, $discussion)) {
                $readable[$post->id()->value] = $post;
            }
        }
        $kept = new KeptQuotations($previous instanceof PostBody ? $this->renderer->quotationsIn($previous->document) : []);

        foreach ($quotations as $quotation) {
            $original = $readable[strtolower($quotation['postId'])] ?? null;
            if ($original instanceof Post && QuotedWords::areIn($quotation['text'], $original->body()->plainText)) {
                continue;
            }
            if ($kept->take($quotation['postId'], $quotation['text'])) {
                continue;
            }

            throw $original instanceof Post
                ? InvalidDocumentException::because(InvalidDocumentException::INVALID_QUOTE, '', 'A quotation does not match the quoted post')
                : InvalidDocumentException::because(InvalidDocumentException::UNKNOWN_POST, '', 'A quoted post cannot be read');
        }
    }

    /**
     * Every reference the post did not have before points at a visible post in a discussion the
     * author may read (one sent by hand could name any id). The ones it had stay: a post hidden
     * since must not stop its author from editing, and a reference shows nothing to a reader who
     * may not read its post.
     *
     * @throws InvalidDocumentException
     */
    private function assertReferencesHold(PostDocument $document, Authenticatable $author, ?PostBody $previous): void
    {
        $kept = $previous instanceof PostBody ? DocumentReferences::of($previous)->referencedPostIds : [];
        $postIds = array_values(array_diff($document->referencedPostIds(), $kept));
        if ($postIds === []) {
            return;
        }

        $readable = 0;
        foreach ($this->posts->findMany(array_map(PostId::fromString(...), $postIds)) as $post) {
            $discussion = $this->discussions->find($post->discussionId());
            if ($post->isVisible() && $discussion instanceof Discussion && $this->access->canRead($author, $discussion)) {
                $readable++;
            }
        }

        if ($readable !== count($postIds)) {
            throw InvalidDocumentException::because(InvalidDocumentException::UNKNOWN_POST, '', 'A referenced post cannot be read');
        }
    }
}
