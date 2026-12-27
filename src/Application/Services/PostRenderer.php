<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Forum\Application\Content\Nodes\EmbedNode;
use Modules\Forum\Application\Content\Nodes\ImageNode;
use Modules\Forum\Application\Content\Nodes\MentionNode;
use Modules\Forum\Application\Content\Nodes\PostQuoteNode;
use Modules\Forum\Application\Content\Nodes\PostReferenceNode;
use Modules\Forum\Application\Content\Nodes\RollNode;
use Modules\Forum\Application\Content\PostDocument;
use Modules\Forum\Application\Content\Rendering\DocumentRenderer;
use Modules\Forum\Application\Content\Rendering\QuoteSource;
use Modules\Forum\Application\Content\Rendering\ReferenceView;
use Modules\Forum\Application\Content\Rendering\RenderContext;
use Modules\Forum\Application\Content\Rendering\RollView;
use Modules\Forum\Application\Content\WithoutQuotes;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\PostImageStorageInterface;
use Modules\Forum\Application\Contracts\PostLinksInterface;
use Modules\Forum\Application\DTOs\PostWriterDTO;
use Modules\Forum\Domain\Entities\DiceRoll;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiceRollRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\AccountId;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * Renders post bodies for a reader. Everything a page of posts needs from outside the
 * documents (mentioned names, quoted posts, image addresses) is looked up once for all of
 * them. A quote names its author and links to the original only when the reader may read that
 * post; otherwise it shows as a plain quotation.
 *
 * A hidden roll shows its result only to a reader HiddenRolls lets in. Plain text (stored with
 * the post, and from there in search, mail, notices and quotations) is written for nobody in
 * particular, so it never holds the result of a roll still secret.
 */
final readonly class PostRenderer
{
    public function __construct(
        private DocumentRenderer $renderer,
        private AccountDirectoryInterface $accounts,
        private PostRepositoryInterface $posts,
        private DiscussionRepositoryInterface $discussions,
        private ForumAccessInterface $access,
        private PostLinksInterface $links,
        private PostImageStorageInterface $images,
        private DiceRollRepositoryInterface $diceRolls,
        private EmbedViews $embedViews,
        private CharacterRepositoryInterface $characters,
        private HiddenRolls $hiddenRolls,
        private CharacterWriterNames $writerNames,
    ) {}

    /**
     * @param  list<PostBody>  $bodies
     * @param  array<int, string|null>  $speakers  by the index of each body: the name of the character it speaks as (rolls say who throws them); missing or null out of character
     * @param  bool  $offerReveal  whether the page lets the reader reveal hidden rolls (not in old versions)
     * @param  bool  $withoutMedia  whether images and embeds are left out
     * @return list<string> the HTML of each, in the same order
     */
    public function toHtml(array $bodies, ?Authenticatable $reader, array $speakers = [], bool $offerReveal = true, bool $withoutMedia = false): array
    {
        $context = $this->contextFor($bodies, $reader, $offerReveal, $withoutMedia);

        return array_map(
            fn (PostBody $body, int $index): string => $this->renderer->toHtml($body->document, $context->withSpeaker($speakers[$index] ?? null)),
            $bodies,
            array_keys($bodies),
        );
    }

    /**
     * How many images and embeds a post holds (what a preview without media leaves out).
     *
     * @return array{images: int, embeds: int}
     */
    public function mediaCounts(PostBody $body): array
    {
        $image = (new ImageNode)->name();
        $embed = (new EmbedNode)->name();
        $found = $this->renderer->attributesOf($body->document, [$image, $embed]);

        return ['images' => count($found[$image] ?? []), 'embeds' => count($found[$embed] ?? [])];
    }

    /**
     * The plain text of a document about to be stored, with the names mentioned accounts have
     * now.
     */
    public function toText(PostDocument $document): string
    {
        return $this->renderer->toText(
            $document->toArray(),
            new RenderContext(accountNames: $this->accounts->namesOf($document->mentionedAccountIds())),
        );
    }

    /**
     * The plain text of a document whose rolls are settled, results included
     * («2d6+3 Ataque = 11») except those of rolls still hidden («Tirada oculta: 2d6+3 Ataque»).
     *
     * @param  array<string, mixed>  $document
     * @param  list<DiceRoll>  $rolls  the document's rolls
     * @param  array<string, string>  $names  names that take the place of an account's own, by account id
     */
    public function plainText(array $document, array $rolls, array $names = []): string
    {
        return $this->plainTexts([$document], [$rolls], $names)[0];
    }

    /**
     * The same for many documents, whose mentioned accounts are looked up once.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array<string, mixed>>  $documents
     * @param  array<TKey, list<DiceRoll>>  $rolls  each document's own
     * @param  array<string, string>  $names
     * @return array<TKey, string>
     */
    public function plainTexts(array $documents, array $rolls, array $names = []): array
    {
        $mentioned = [];
        foreach ($documents as $document) {
            $mentioned = [...$mentioned, ...$this->mentionedIn($document)];
        }
        $names = [...$this->accounts->namesOf($this->distinct($mentioned)), ...$names];

        $texts = [];
        foreach ($documents as $key => $document) {
            $views = [];
            foreach ($rolls[$key] ?? [] as $roll) {
                $views[$roll->id] = RollView::of($roll);
            }
            $texts[$key] = $this->renderer->toText($document, new RenderContext(accountNames: $names, rolls: $views));
        }

        return $texts;
    }

    /**
     * What a stored post says of its own, without what it quotes, with the names of now.
     */
    public function textWithoutQuotes(Post $post): string
    {
        /** @var array<string, mixed> $document */
        $document = WithoutQuotes::of($post->body()->document);

        return trim($this->plainText($document, $this->diceRolls->ofPosts([$post->id()->value])[$post->id()->value] ?? []));
    }

    /**
     * The plain text of posts already stored, with the names the mentioned accounts have now: the
     * stored one keeps those of when it was written (forum#227). Only a post that mentions somebody is
     * written again; any other says what it has stored. What is quoted, and what a quotation is
     * checked against, comes from here.
     *
     * @param  list<Post>  $posts
     * @return array<string, string> by post id
     */
    public function textsNow(array $posts): array
    {
        $texts = [];
        $mentioning = [];
        $accountIds = [];
        foreach ($posts as $post) {
            $id = $post->id()->value;
            $texts[$id] = $post->body()->plainText;
            $mentioned = $this->mentionedIn($post->body()->document);
            if ($mentioned !== []) {
                $mentioning[$id] = $post;
                $accountIds = [...$accountIds, ...$mentioned];
            }
        }

        if ($mentioning === []) {
            return $texts;
        }

        $names = $this->accounts->namesOf($this->distinct($accountIds));
        $views = [];
        foreach ($this->diceRolls->ofPosts(array_keys($mentioning)) as $rolls) {
            foreach ($rolls as $roll) {
                $views[$roll->id] = RollView::of($roll);
            }
        }
        $context = new RenderContext(accountNames: $names, rolls: $views);

        foreach ($mentioning as $id => $post) {
            $texts[$id] = trim($this->renderer->toText($post->body()->document, $context));
        }

        return $texts;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function mentionedIn(array $document): array
    {
        $mention = (new MentionNode)->name();
        $found = $this->renderer->attributesOf($document, [$mention]);

        return $this->distinct(array_map(static fn (array $attributes): ?string => AccountId::normalize(is_string($attributes['id'] ?? null) ? $attributes['id'] : ''), $found[$mention] ?? []));
    }

    /**
     * The quotations of a document about to be stored, each with the post it names and its
     * text as plain text.
     *
     * @return list<array{postId: string, text: string}>
     */
    public function quotations(PostDocument $document): array
    {
        return $this->quotationsIn($document->toArray());
    }

    /**
     * The same for a document already checked.
     *
     * @param  array<string, mixed>  $document
     * @return list<array{postId: string, text: string}>
     */
    public function quotationsIn(array $document): array
    {
        $context = new RenderContext(accountNames: $this->accounts->namesOf($this->mentionedIn($document)));
        $quotations = [];

        foreach ($this->renderer->nodesOf($document, (new PostQuoteNode)->name()) as $node) {
            $postId = is_array($node['attrs'] ?? null) ? ($node['attrs']['postId'] ?? null) : null;
            if (is_string($postId)) {
                $quotations[] = [
                    'postId' => $postId,
                    'text' => $this->renderer->toText(['type' => 'doc', 'content' => $node['content'] ?? []], $context),
                ];
            }
        }

        return $quotations;
    }

    /**
     * @param  list<PostBody>  $bodies
     */
    private function contextFor(array $bodies, ?Authenticatable $reader, bool $offerReveal, bool $withoutMedia = false): RenderContext
    {
        $mention = (new MentionNode)->name();
        $quote = (new PostQuoteNode)->name();
        $reference = (new PostReferenceNode)->name();
        $roll = (new RollNode)->name();
        $embed = (new EmbedNode)->name();
        $accountIds = [];
        $postIds = [];
        $referencedIds = [];
        $rollIds = [];
        $embeds = [];

        foreach ($bodies as $body) {
            $found = $this->renderer->attributesOf($body->document, [$mention, $quote, $reference, $roll, $embed]);
            foreach ($found[$embed] ?? [] as $attributes) {
                $embeds[] = $attributes;
            }
            foreach ($found[$mention] ?? [] as $attributes) {
                $accountIds[] = AccountId::normalize(is_string($attributes['id'] ?? null) ? $attributes['id'] : '');
            }
            foreach ($found[$quote] ?? [] as $attributes) {
                $postIds[] = AccountId::normalize(is_string($attributes['postId'] ?? null) ? $attributes['postId'] : '');
            }
            foreach ($found[$reference] ?? [] as $attributes) {
                $referencedIds[] = AccountId::normalize(is_string($attributes['postId'] ?? null) ? $attributes['postId'] : '');
            }
            foreach ($found[$roll] ?? [] as $attributes) {
                $rollIds[] = is_string($attributes['rollId'] ?? null) ? $attributes['rollId'] : null;
            }
        }

        $quoted = $this->distinct($postIds);
        $referenced = $this->distinct($referencedIds);
        // Quoted and referenced posts are looked up together, once
        $found = $this->lookUp(array_values(array_unique([...$quoted, ...$referenced])), $reader);

        return new RenderContext(
            accountNames: $this->accounts->namesOf($this->distinct($accountIds)),
            quotes: $this->quoteSources(array_intersect_key($found['readable'], array_flip($quoted)), $reader),
            imageUrl: fn (string $path): ?string => $this->images->url($path),
            rolls: $this->rollViews($this->distinct($rollIds), $reader, $offerReveal),
            embeds: $this->embedViews->for($embeds),
            references: $this->referenceViews($referenced, $found),
            omitsMedia: $withoutMedia,
        );
    }

    /**
     * The posts among the ids that exist, and those the reader may read with their discussion.
     *
     * @param  list<string>  $postIds
     * @return array{found: array<string, Post>, readable: array<string, array{Post, Discussion}>}
     */
    private function lookUp(array $postIds, ?Authenticatable $reader): array
    {
        if ($postIds === []) {
            return ['found' => [], 'readable' => []];
        }

        /** @var array<string, Discussion|null> $discussions */
        $discussions = [];
        $found = [];
        $readable = [];
        foreach ($this->posts->findMany(array_map(PostId::fromString(...), $postIds)) as $post) {
            $found[$post->id()->value] = $post;
            $discussionId = $post->discussionId()->value;
            if (! array_key_exists($discussionId, $discussions)) {
                $discussion = $this->discussions->find(DiscussionId::fromString($discussionId));
                $discussions[$discussionId] = $discussion instanceof Discussion && $this->access->canRead($reader, $discussion) ? $discussion : null;
            }

            $discussion = $discussions[$discussionId];
            if ($discussion instanceof Discussion && $post->isVisible()) {
                $readable[$post->id()->value] = [$post, $discussion];
            }
        }

        return ['found' => $found, 'readable' => $readable];
    }

    /**
     * A referenced post the reader may read shows where it is; any other that exists shows only
     * its number. One that is gone has no view (it shows as unknown).
     *
     * @param  list<string>  $postIds
     * @param  array{found: array<string, Post>, readable: array<string, array{Post, Discussion}>}  $found
     * @return array<string, ReferenceView>
     */
    private function referenceViews(array $postIds, array $found): array
    {
        $views = [];
        foreach ($postIds as $postId) {
            $post = $found['found'][$postId] ?? null;
            if (! $post instanceof Post) {
                continue;
            }

            $readable = $found['readable'][$postId] ?? null;
            $url = $readable === null ? null : $this->links->urlFor($post, $readable[1]);
            $views[$postId] = $url === null
                ? new ReferenceView($post->number()?->value)
                : new ReferenceView($post->number()?->value, $url, $this->links->previewUrlFor($post), $readable[1]->title()->value);
        }

        return $views;
    }

    /**
     * @param  list<string>  $rollIds
     * @return array<string, RollView>
     */
    private function rollViews(array $rollIds, ?Authenticatable $reader, bool $offerReveal): array
    {
        return $rollIds === [] ? [] : $this->hiddenRolls->viewsFor($this->diceRolls->findMany($rollIds), $reader, $offerReveal);
    }

    /**
     * @param  array<string, array{Post, Discussion}>  $readable  the quoted posts the reader may read
     * @return array<string, QuoteSource>
     */
    private function quoteSources(array $readable, ?Authenticatable $reader): array
    {
        if ($readable === []) {
            return [];
        }

        $names = $this->accounts->namesOf($this->distinct(array_values(array_map(static fn (array $pair): ?string => $pair[0]->authorId(), $readable))));
        // A post that speaks as a shared character is quoted under its name, never its author's
        $shared = [];
        foreach ($this->characters->findMany(array_values(array_filter(array_map(static fn (array $pair): ?CharacterId => $pair[0]->characterId(), $readable)))) as $character) {
            if ($character->isNpc()) {
                $shared[$character->id()->value] = $character->name();
            }
        }

        // In character, never the account of someone without a public name (forum#139), except
        // for the reader's own posts
        $readerId = ForumBrowser::accountId($reader);
        $writers = [];
        foreach ($readable as $id => [$post]) {
            if ($readerId === null || $post->authorId() !== $readerId) {
                $writers[$id] = new PostWriterDTO($post->authorId(), $post->characterId()?->value, $post->spokeAsRemovedCharacter());
            }
        }
        $inCharacter = $this->writerNames->namesFor($writers, $reader);

        $sources = [];
        foreach ($readable as $id => [$post, $discussion]) {
            $sharedName = $shared[$post->characterId()->value ?? ''] ?? null;
            $sources[$post->id()->value] = new QuoteSource(
                authorName: $sharedName ?? $inCharacter[$id]->name ?? ($post->authorId() === null ? null : ($names[$post->authorId()] ?? null)),
                url: $this->links->urlFor($post, $discussion),
            );
        }

        return $sources;
    }

    /**
     * @param  list<string|null>  $values
     * @return list<string>
     */
    private function distinct(array $values): array
    {
        return array_values(array_unique(array_filter($values, static fn (?string $value): bool => $value !== null)));
    }
}
