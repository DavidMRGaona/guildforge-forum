<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\Media\Services\MediaFileReleaserInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Content\Nodes\EmbedNode;
use Modules\Forum\Application\Content\Nodes\ImageNode;
use Modules\Forum\Application\Content\Rendering\DocumentRenderer;
use Modules\Forum\Application\Contracts\ForumNoticesInterface;
use Modules\Forum\Application\Services\PostRenderer;
use Modules\Forum\Domain\Enums\PostReferenceKind;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Repositories\DiceRollRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\DiscussionTitle;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\DiceRollModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\DiscussionModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\EmbedCardModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostRevisionModel;

/**
 * What an erasure does to the forum's conversations (forum#184), in the caller's transaction:
 *
 * - What readers see stays, under the site's anonymous name, since it belongs to other people's
 *   conversations. Only the person's address and full name are taken out of their own posts, the
 *   titles of their discussions and the quotations of those posts.
 * - What readers do not see goes: posts awaiting approval, and the words of those they deleted, of
 *   those moderation hid and of every earlier version. The numbering keeps its place.
 * - The plain text of whoever mentions them is written again. The core renames the account after
 *   this, so the anonymous name is given here instead of read from the account.
 *
 * The posts that stay as they are are only read, however many. The discussions of the ones that
 * change are held in id order, as whoever writes in them does, and never their categories: nothing
 * here changes a counter, which only count what readers see.
 */
final readonly class PostsEraser
{
    private const int CHUNK = 500;

    public function __construct(
        private NamesInDocuments $names,
        private PostRenderer $renderer,
        private DocumentRenderer $documents,
        private DiceRollRepositoryInterface $rolls,
        private ForumNoticesInterface $notices,
        private MediaFileReleaserInterface $files,
    ) {}

    public function erase(ErasedPerson $person): void
    {
        [$own, $changing, $cards] = $this->readOwn($person);
        $unopened = $this->unopenedDiscussions($person);
        $titles = $this->titlesNaming($person);
        $others = $this->othersNaming($person, $own);

        $this->hold([...$unopened, ...$titles, ...$this->discussionsOf([...$changing, ...$others['posts'], ...$others['revised']])]);

        $images = $this->dropRevisions($person);
        foreach ($unopened as $id) {
            $images = [...$images, ...$this->dropDiscussion($id)];
        }
        foreach ($changing as $id) {
            $images = [...$images, ...$this->settle($id, $person)];
        }
        foreach ($titles as $id) {
            $this->retitle($id, $person);
        }
        foreach ($others['posts'] as $id) {
            $this->rewriteOthers(PostModel::query()->find($id), $person, $own);
        }
        foreach ($others['revisions'] as $id) {
            $this->rewriteOthers(PostRevisionModel::query()->find($id), $person, $own);
        }
        $this->unnameRolls($person);
        $this->unnameCards($person, $cards);

        // Deleted once everything commits, and only the ones no post shows any more
        foreach (array_unique($images) as $path) {
            $this->files->release($path);
        }
    }

    /**
     * Whether a post is no longer for readers, so its words go: awaiting approval, deleted by its
     * author or hidden by moderation (before the account was anonymized: later it is somebody's
     * decision about a post that names nobody).
     */
    private function isOutOfSight(PostModel $post, ErasedPerson $person): bool
    {
        if ($post->content_purged_at !== null) {
            return false;
        }

        return match (PostStatus::from($post->status)) {
            PostStatus::Pending, PostStatus::Deleted => true,
            PostStatus::Hidden => $person->anonymizedAt === null || (string) $post->getRawOriginal('updated_at') <= $person->anonymizedAt,
            PostStatus::Visible => false,
        };
    }

    /**
     * The person's posts, the ones among them that change, and the embedded posts they show.
     *
     * @return array{array<string, true>, list<string>, array<string, true>}
     */
    private function readOwn(ErasedPerson $person): array
    {
        $own = [];
        $changing = [];
        $cards = [];
        $embed = (new EmbedNode)->name();
        foreach (PostModel::query()->where('author_id', $person->userId)->select(['id', 'status', 'body', 'content_purged_at', 'updated_at'])->lazyById(self::CHUNK) as $post) {
            $own[strtolower($post->id)] = true;
            if ($this->isOutOfSight($post, $person)) {
                $changing[] = $post->id;
            } elseif ($person->isKnown()) {
                if ($this->names->redact($post->body, $person) !== $post->body) {
                    $changing[] = $post->id;
                }
                foreach ($this->documents->attributesOf($post->body, [$embed])[$embed] ?? [] as $attributes) {
                    if (is_string($attributes['service'] ?? null) && is_string($attributes['id'] ?? null)) {
                        $cards[$attributes['service'].' '.$attributes['id']] = true;
                    }
                }
            }
        }

        return [$own, $changing, $cards];
    }

    /**
     * Discussions the person started that nobody but moderation reads yet.
     *
     * @return list<string>
     */
    private function unopenedDiscussions(ErasedPerson $person): array
    {
        return $this->ids(DiscussionModel::query()->where('author_id', $person->userId)->where('awaiting_approval', true)->pluck('id')->all());
    }

    /**
     * @return list<string>
     */
    private function titlesNaming(ErasedPerson $person): array
    {
        if (! $person->isKnown()) {
            return [];
        }

        return $this->ids(DiscussionModel::query()->where('author_id', $person->userId)->where('awaiting_approval', false)->pluck('title', 'id')
            ->filter(static fn (mixed $title): bool => is_string($title) && $person->namedIn($title) !== [])
            ->keys()
            ->all());
    }

    /**
     * Other people's posts, and earlier versions of theirs, that mention the person or quote them.
     *
     * @param  array<string, true>  $own
     * @return array{posts: list<string>, revisions: list<string>, revised: list<string>}
     */
    private function othersNaming(ErasedPerson $person, array $own): array
    {
        // A mention keeps the account id in the document, whatever the database does to its JSON
        $mention = '%'.$person->userId.'%';
        $posts = PostModel::query()->whereRaw('CAST(body AS TEXT) LIKE ?', [$mention])->pluck('id')->all();
        $quotes = $person->isKnown() && $own !== [];
        if ($quotes) {
            $posts = [...$posts, ...DB::table('forum_post_references as quotes')
                ->join('forum_posts as quoted', 'quoted.id', '=', 'quotes.target_post_id')
                ->where('quotes.kind', PostReferenceKind::Quote->value)
                ->where('quoted.author_id', $person->userId)
                ->distinct()
                ->pluck('quotes.source_post_id')
                ->all()];
        }

        // What an earlier version quotes is not kept apart: any that quotes somebody is read
        $revisions = PostRevisionModel::query()
            ->where(static fn (Builder $query): Builder => $query
                ->whereRaw('CAST(body AS TEXT) LIKE ?', [$mention])
                ->when($quotes, static fn (Builder $query): Builder => $query->orWhereRaw('CAST(body AS TEXT) LIKE ?', ['%"postQuote"%'])))
            ->pluck('post_id', 'id');
        $revisions = $revisions->reject(static fn (mixed $postId): bool => is_string($postId) && isset($own[strtolower($postId)]));

        return ['posts' => $this->ids($posts), 'revisions' => $this->ids($revisions->keys()->all()), 'revised' => $this->ids($revisions->values()->all())];
    }

    /**
     * @param  list<string>  $postIds
     * @return list<string>
     */
    private function discussionsOf(array $postIds): array
    {
        $discussions = [];
        foreach (array_chunk($postIds, self::CHUNK) as $chunk) {
            $discussions = [...$discussions, ...PostModel::query()->whereKey($chunk)->distinct()->pluck('discussion_id')->all()];
        }

        return $this->ids($discussions);
    }

    /**
     * @param  list<string>  $discussionIds
     */
    private function hold(array $discussionIds): void
    {
        $ids = array_values(array_unique($discussionIds));
        sort($ids, SORT_STRING);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            DiscussionModel::query()->whereKey($chunk)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Earlier versions are only read by moderation: none is left.
     *
     * @return list<string> the images they showed
     */
    private function dropRevisions(ErasedPerson $person): array
    {
        $ofPerson = static fn (): Builder => PostRevisionModel::query()->whereIn('post_id', PostModel::query()->select('id')->where('author_id', $person->userId));
        $images = [];
        foreach ($ofPerson()->select(['id', 'body'])->lazyById(self::CHUNK) as $revision) {
            $images = [...$images, ...$this->uploadsIn($revision->body)];
        }
        $ofPerson()->delete();

        return $images;
    }

    /**
     * @return list<string> the images its posts showed
     */
    private function dropDiscussion(string $id): array
    {
        $images = [];
        foreach (PostModel::query()->where('discussion_id', $id)->get(['id', 'body']) as $post) {
            $images = [...$images, ...$this->uploadsIn($post->body)];
        }

        // Through the model, so the site search and the activity contract are told
        DiscussionModel::query()->find($id)?->delete();
        $this->notices->forgetDiscussion(DiscussionId::fromString($id));

        return $images;
    }

    /**
     * One of the person's posts, as it is now that its discussion is held.
     *
     * @return list<string> the images it no longer shows
     */
    private function settle(string $id, ErasedPerson $person): array
    {
        $post = PostModel::query()->find($id);
        if (! $post instanceof PostModel) {
            return [];
        }

        if (! $this->isOutOfSight($post, $person)) {
            $this->store($post, $this->names->redact($post->body, $person), $person);

            return [];
        }

        $images = $this->uploadsIn($post->body);
        if ($post->status === PostStatus::Pending->value) {
            $post->delete();

            return $images;
        }

        $now = CarbonImmutable::now();
        $empty = PostBody::empty();
        DiceRollModel::query()->where('post_id', $post->id)->delete();
        DB::table('forum_post_references')->where('source_post_id', $post->id)->delete();
        $post->forceFill([
            'status' => PostStatus::Deleted->value,
            'body' => $empty->document,
            'plain_text' => $empty->plainText,
            'hidden_reason' => null,
            'deleted_at' => $post->deleted_at ?? $now,
            'content_purged_at' => $now,
        ])->save();

        return $images;
    }

    private function retitle(string $id, ErasedPerson $person): void
    {
        $discussion = DiscussionModel::query()->find($id);
        if (! $discussion instanceof DiscussionModel) {
            return;
        }

        $discussion->timestamps = false;
        $discussion->update(['title' => mb_substr($person->redact($discussion->title), 0, DiscussionTitle::MAX_LENGTH)]);

        // The moderation log keeps the title as it was when something was done to the discussion
        foreach (ModerationLogModel::query()->where('discussion_id', $id)->get() as $entry) {
            $details = $entry->details ?? [];
            if (is_string($details['discussion_title'] ?? null)) {
                $entry->update(['details' => [...$details, 'discussion_title' => $person->redact($details['discussion_title'])]]);
            }
        }
    }

    /**
     * @param  array<string, true>  $own
     */
    private function rewriteOthers(PostModel|PostRevisionModel|null $row, ErasedPerson $person, array $own): void
    {
        if ($row === null) {
            return;
        }

        $document = $person->isKnown() ? $this->names->redactQuotesOf($row->body, $person, $own) : $row->body;
        $mentions = in_array($person->userId, DocumentReferences::of(new PostBody($row->body, ''))->mentionedAccountIds, true);
        if ($mentions || $document !== $row->body) {
            $this->store($row, $document, $person);
        }
    }

    /**
     * @param  array<array-key, mixed>  $document
     */
    private function store(PostModel|PostRevisionModel $row, array $document, ErasedPerson $person): void
    {
        /** @var array<string, mixed> $document */
        $rolls = $this->rolls->ofPost(PostId::fromString($row instanceof PostModel ? $row->id : $row->post_id));
        $row->body = $document;
        $row->plain_text = mb_substr(
            $this->renderer->plainText($document, $rolls, [$person->userId => $person->anonymousName]),
            0,
            PostBody::MAX_PLAIN_TEXT_LENGTH,
        );
        // Not an edit: nothing in the post says it changed. Saved through the model, so the search is told
        $row->timestamps = false;
        $row->save();
    }

    /**
     * A roll that could not be read keeps what was written instead.
     */
    private function unnameRolls(ErasedPerson $person): void
    {
        if (! $person->isKnown()) {
            return;
        }

        foreach (DiceRollModel::query()->where('rolled_by', $person->userId)->whereNotNull('error')->lazyById(self::CHUNK) as $roll) {
            $roll->update(['expression' => mb_substr($person->redact($roll->expression), 0, 200)]);
        }
    }

    /**
     * The card of an embedded post says who wrote it on the other service: no longer when it is
     * the person, by their full name anywhere or by any name in what they embedded themselves.
     *
     * @param  array<string, true>  $own  the cards their posts show
     */
    private function unnameCards(ErasedPerson $person, array $own): void
    {
        if (! $person->isKnown() && $own === []) {
            return;
        }

        foreach (EmbedCardModel::query()->whereNotNull('author_name')->select(['id', 'service', 'embed_id', 'author_name'])->lazyById(self::CHUNK) as $card) {
            if ($person->isCalled((string) $card->author_name, isset($own[$card->service.' '.$card->embed_id]))) {
                $card->update(['author_name' => null]);
            }
        }
    }

    /**
     * Images uploaded to the forum. The copies of images from other sites are nobody's: they are
     * found again by their address.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<string>
     */
    private function uploadsIn(array $document): array
    {
        $image = (new ImageNode)->name();
        $paths = array_map(ImageNode::storedPath(...), $this->documents->attributesOf($document, [$image])[$image] ?? []);

        return array_values(array_filter($paths, static fn (?string $path): bool => $path !== null && str_starts_with($path, ImageNode::FOLDER)));
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<string>
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, is_string(...))));
    }
}
