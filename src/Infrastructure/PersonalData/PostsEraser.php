<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Content\DocumentReferences;
use Modules\Forum\Application\Content\Nodes\EmbedNode;
use Modules\Forum\Application\Content\Rendering\DocumentRenderer;
use Modules\Forum\Application\Contracts\ForumCountersInterface;
use Modules\Forum\Application\Contracts\ForumNoticesInterface;
use Modules\Forum\Application\Services\PostUploads;
use Modules\Forum\Domain\Enums\PostReferenceKind;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\DiscussionTitle;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\CharacterModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\DiceRollModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\DiscussionModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\EmbedCardModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostRevisionModel;

/**
 * What an erasure does to the forum's conversations (forum#184), in the caller's transaction:
 *
 * - What readers see stays, under the site's anonymous name, since it belongs to other people's
 *   conversations. Only the person's address and full name are taken out of their own posts, the
 *   titles of their discussions and the quotations of those posts.
 * - What readers do not see goes: posts awaiting approval, and the words of those they deleted, of
 *   those moderation hid, on their own or with their whole discussion, and of every earlier version.
 *   The numbering keeps its place. The title of a hidden discussion of theirs goes too.
 * - The plain text of whoever mentions them is written again. The core renames the account after
 *   this, so the anonymous name is given here instead of read from the account.
 * - The notices that show an excerpt of a post that changes go: they hold what it said before, and one
 *   of a post written as a character may name no account the core could find it by (forum#197). Those of
 *   the posts that only mention the person declare them, so the core forgets them (forum#198). Those that
 *   say a title that changes, are of a post with earlier versions or name a character called as the person
 *   go too, and what they wrote since the last digest has its line written again (forum#202).
 *
 * The posts that stay as they are are only read, however many. The discussions of the ones that
 * change are held in id order, as whoever writes in them does, and never their categories: nothing
 * here changes what a category counts, which is only what readers see. Whoever opens the dialog to
 * delete their account runs all of this too, so the discussions are held as little as possible: how
 * each text will read is worked out before, and then written in blocks (TextRewriter).
 */
final readonly class PostsEraser
{
    private const int CHUNK = 500;

    /** How much text is prepared at most, of all that is written */
    public const int MAX_PREPARED = 24 * 1024 * 1024;

    /** A line of the digest waits a day at most: older posts have none to write again */
    private const int DIGEST_DAYS = 2;

    public function __construct(
        private NamesInDocuments $names,
        private TextRewriter $texts,
        private DocumentRenderer $documents,
        private ForumNoticesInterface $notices,
        private PostUploads $uploads,
        private HiddenByModeration $hidden,
        private ForumCountersInterface $counters,
        private int $preparedAtMost = self::MAX_PREPARED,
    ) {}

    public function erase(ErasedPerson $person): void
    {
        $hidden = $this->hidden->discussions($person);
        $later = $this->hidden->laterPosts($person);
        $arrived = $this->hidden->laterArrivals($person);
        [$own, $changing, $cards] = $this->readOwn($person, $hidden, $later, $arrived);
        $unopened = $this->unopenedDiscussions($person);
        $hiddenTitles = $this->hiddenTitles($person, $hidden);
        $titles = array_values(array_diff($this->titlesNaming($person), $hiddenTitles));
        $others = $this->othersNaming($person, $own);

        // What takes time is done before anybody has to wait: how each text will read
        // (also of what nobody sees now, since moderation may show it again while its discussion is waited for)
        $ownText = fn (PostModel|PostRevisionModel $post): array => $this->names->redact($post->body, $person);
        $othersText = fn (PostModel|PostRevisionModel $row): ?array => $this->withoutPerson($row, $person, $own);
        $room = new PreparedRoom($this->preparedAtMost);
        // Most quotations of the person name nobody. Whoever mentions or quotes them from now on waits for their
        // account (FreshBody), so what does not change by now never will, and nobody has to wait for it
        $othersTexts = $this->texts->prepare(PostModel::class, $others['posts'], $othersText, $person, $room);
        $othersPosts = $this->changing($others['posts'], $othersTexts);
        $revisionTexts = $this->texts->prepare(PostRevisionModel::class, array_keys($others['revisions']), $othersText, $person, $room);
        $othersRevisions = $this->changing(array_keys($others['revisions']), $revisionTexts);
        // Last, with the room that is left: their discussions are held anyway, prepared or not
        $ownTexts = $this->texts->prepare(PostModel::class, $changing, $ownText, $person, $room);

        $changed = $this->discussionsOf($changing);
        $this->hold([...$unopened, ...$titles, ...$hiddenTitles, ...$changed, ...$this->discussionsOf([...$othersPosts, ...array_values(array_intersect_key($others['revisions'], array_fill_keys($othersRevisions, true)))])]);
        // Shown again while they were waited for, readers see them: what they say stays
        $hidden = array_intersect_key($hidden, $this->hidden->discussions($person));
        // Whoever takes the person out of their own post meanwhile does not wait for the account, and what the
        // post said is kept as an earlier version. From here on it says nothing of theirs any more
        $othersRevisions = [...$othersRevisions, ...$this->versionsSince($others['posts'], $others['revisions'])];

        [$images, $edited] = $this->dropRevisions($person);
        foreach ($unopened as $id) {
            $images = [...$images, ...$this->dropDiscussion($id)];
        }
        sort($changing, SORT_STRING);
        foreach (array_chunk($changing, self::CHUNK) as $chunk) {
            $unseen = [];
            $seen = [];
            foreach (PostModel::heldTogether($chunk) as $post) {
                if ($this->isOutOfSight($post, $hidden, $later, $arrived)) {
                    $unseen[] = $post;
                } else {
                    $seen[] = $post;
                }
            }
            $images = [...$images, ...$this->empty($unseen)];
            $this->texts->write($seen, $ownTexts, $ownText, $person);
            $ownTexts = array_diff_key($ownTexts, array_fill_keys($chunk, true));
        }
        // Its own count: a hidden discussion's posts were still counted in it
        foreach (array_filter($changed, static fn (string $id): bool => isset($hidden[strtolower($id)])) as $id) {
            $this->counters->refreshDiscussion(DiscussionId::fromString($id));
        }
        $removed = array_intersect_key(array_fill_keys(array_map(strtolower(...), $hiddenTitles), true), $hidden);
        $this->retitle([...$titles, ...$hiddenTitles], static fn (DiscussionModel $discussion): string => isset($removed[strtolower($discussion->id)]) ? self::removedTitle() : $person->redact($discussion->title));
        // A notice that only mentions the person declares them, and the core finds it: these say what was quoted
        $rewritten = [
            ...$this->texts->rewrite(PostModel::class, $othersPosts, $othersTexts, $othersText, $person),
            ...$this->texts->rewrite(PostRevisionModel::class, $othersRevisions, $revisionTexts, $othersText, $person),
        ];
        $this->unnameRolls($person);
        $this->unnameCards($person, $cards);
        $retitled = [...$titles, ...$hiddenTitles];
        $this->notices->forgetTitles(array_map(DiscussionId::fromString(...), $retitled));
        $this->notices->forgetPosts(array_map(PostId::fromString(...), $this->ids([
            ...$changing, ...$rewritten, ...$edited, ...$this->asNamesake($person), ...$this->sinceLastDigest($person, $retitled),
        ])));

        // Deleted once everything commits, and only the ones no post shows any more
        $this->uploads->release($images);
    }

    /**
     * Whether a post is no longer for readers, so its words go: awaiting approval, deleted by its
     * author or hidden by moderation, on its own or with its discussion (HiddenByModeration).
     *
     * @param  array<string, true>  $hidden  discussions
     * @param  array<string, true>  $later  posts hidden once the account was anonymized
     * @param  array<string, true>  $arrived  posts moved into their discussion since then
     */
    private function isOutOfSight(PostModel $post, array $hidden, array $later, array $arrived): bool
    {
        if ($post->content_purged_at !== null) {
            return false;
        }

        return match (PostStatus::from($post->status)) {
            PostStatus::Pending, PostStatus::Deleted => true,
            PostStatus::Hidden => ! isset($later[strtolower($post->id)]),
            PostStatus::Visible => isset($hidden[strtolower($post->discussion_id)]) && ! isset($arrived[strtolower($post->id)]),
        };
    }

    /**
     * The person's posts, the ones among them that change, and the embedded posts they show.
     *
     * @param  array<string, true>  $hidden
     * @param  array<string, true>  $later
     * @param  array<string, true>  $arrived
     * @return array{array<string, true>, list<string>, array<string, true>}
     */
    private function readOwn(ErasedPerson $person, array $hidden, array $later, array $arrived): array
    {
        $own = [];
        $changing = [];
        $cards = [];
        $embed = (new EmbedNode)->name();
        foreach (PostModel::query()->where('author_id', $person->userId)->select(['id', 'discussion_id', 'status', 'body', 'content_purged_at'])->lazyById(self::CHUNK) as $post) {
            $own[strtolower($post->id)] = true;
            if ($person->isKnown()) {
                foreach ($this->documents->attributesOf($post->body, [$embed])[$embed] ?? [] as $attributes) {
                    if (is_string($attributes['service'] ?? null) && is_string($attributes['id'] ?? null)) {
                        $cards[$attributes['service'].' '.$attributes['id']] = true;
                    }
                }
            }
            if ($this->isOutOfSight($post, $hidden, $later, $arrived)) {
                $changing[] = $post->id;
            } elseif ($person->isKnown() && $this->names->redact($post->body, $person) !== $post->body) {
                $changing[] = $post->id;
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
     * The person's hidden discussions whose title is still the one they wrote.
     *
     * @param  array<string, true>  $hidden
     * @return list<string>
     */
    private function hiddenTitles(ErasedPerson $person, array $hidden): array
    {
        $titles = DiscussionModel::query()
            ->where('author_id', $person->userId)
            ->where('is_hidden', true)
            ->where('awaiting_approval', false)
            ->where('title', '!=', self::removedTitle())
            ->pluck('id')
            ->all();
        $later = $this->hidden->laterTitles($person);

        return array_values(array_filter($this->ids($titles), static fn (string $id): bool => isset($hidden[strtolower($id)]) && ! isset($later[strtolower($id)])));
    }

    /** What a hidden discussion is called once its author is erased */
    public static function removedTitle(): string
    {
        return __('forum::personal_data.posts.removed_title');
    }

    /**
     * Other people's posts, and earlier versions of theirs, that mention the person or quote them.
     *
     * @param  array<string, true>  $own
     * @return array{posts: list<string>, revisions: array<string, string>} the revisions with the post of each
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

        /** @var array<string, string> $postOf */
        $postOf = $revisions->filter(static fn (mixed $postId): bool => is_string($postId))->all();

        return ['posts' => $this->ids($posts), 'revisions' => $postOf];
    }

    /**
     * Those that will say something else, or were not looked at yet.
     *
     * @param  list<string>  $ids
     * @param  array<string, RewrittenText>  $texts
     * @return list<string>
     */
    private function changing(array $ids, array $texts): array
    {
        return array_values(array_filter($ids, static fn (string $id): bool => ! isset($texts[$id]) || $texts[$id]->isWritten()));
    }

    /**
     * Earlier versions of other people's posts that were not there when they were read.
     *
     * @param  list<string>  $postIds
     * @param  array<string, string>  $known  by id
     * @return list<string>
     */
    private function versionsSince(array $postIds, array $known): array
    {
        $versions = [];
        foreach (array_chunk($postIds, self::CHUNK) as $chunk) {
            $versions = [...$versions, ...PostRevisionModel::query()->whereIn('post_id', $chunk)->pluck('id')->all()];
        }

        return array_values(array_filter($this->ids($versions), static fn (string $id): bool => ! isset($known[$id])));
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
     * Earlier versions are only read by moderation: none is left. A notice may still say what one of them
     * said, or the character it spoke as, which is gone by now: so whatever they said, their posts are told.
     *
     * @return array{list<string>, list<string>} the images they showed, and the posts they were of
     */
    private function dropRevisions(ErasedPerson $person): array
    {
        $ofPerson = static fn (): Builder => PostRevisionModel::query()->whereIn('post_id', PostModel::query()->select('id')->where('author_id', $person->userId));
        $images = [];
        $edited = [];
        foreach ($ofPerson()->select(['id', 'post_id', 'body'])->lazyById(self::CHUNK) as $revision) {
            $images = [...$images, ...$this->uploads->in($revision->body)];
            $edited[$revision->post_id] = $revision->post_id;
        }
        $ofPerson()->delete();

        return [$images, array_values($edited)];
    }

    /**
     * The posts of their characters called as they are, whose notices say it. The source of the characters
     * ran before this one and left those without a name.
     *
     * @return list<string>
     */
    private function asNamesake(ErasedPerson $person): array
    {
        return $person->isKnown() ? $this->ids(PostModel::query()
            ->whereIn('character_id', CharacterModel::query()->select('id')->where('owner_id', $person->userId)->where('name', CharactersPersonalDataSource::unnamed()))
            ->pluck('id')->all()) : [];
    }

    /**
     * Posts whose line of the digest goes with the account, or with the title it says, and may not have
     * gone out yet. Not once more when going over an account already erased.
     *
     * @param  list<string>  $retitled
     * @return list<string>
     */
    private function sinceLastDigest(ErasedPerson $person, array $retitled): array
    {
        return $person->isKnown() ? $this->ids(PostModel::query()
            ->where('published_at', '>=', CarbonImmutable::now()->subDays(self::DIGEST_DAYS))
            ->where(static fn (Builder $query): Builder => $query->where('author_id', $person->userId)->orWhereIn('discussion_id', $retitled))
            ->pluck('id')->all()) : [];
    }

    /**
     * @return list<string> the images its posts showed
     */
    private function dropDiscussion(string $id): array
    {
        $images = [];
        foreach (PostModel::query()->where('discussion_id', $id)->get(['id', 'body']) as $post) {
            $images = [...$images, ...$this->uploads->in($post->body)];
        }

        // Through the model, so the site search and the activity contract are told
        DiscussionModel::query()->find($id)?->delete();
        $this->notices->forgetDiscussion(DiscussionId::fromString($id));

        return $images;
    }

    /**
     * Posts of the person that readers do not see: the ones awaiting approval go, and the rest keep their place.
     *
     * @param  list<PostModel>  $posts
     * @return list<string> the images they no longer show
     */
    private function empty(array $posts): array
    {
        $images = [];
        $pending = [];
        $numbered = [];
        foreach ($posts as $post) {
            $images = [...$images, ...$this->uploads->in($post->body)];
            if ($post->status === PostStatus::Pending->value) {
                $pending[] = $post;
            } else {
                $numbered[] = $post;
            }
        }

        // Through the models, so the site search and the activity contract are told
        PostModel::deleteTogether($pending);

        $now = CarbonImmutable::now();
        $empty = PostBody::empty();
        $ids = array_map(static fn (PostModel $post): string => $post->id, $numbered);
        DiceRollModel::query()->whereIn('post_id', $ids)->delete();
        DB::table('forum_post_references')->whereIn('source_post_id', $ids)->delete();
        foreach ($numbered as $post) {
            $post->forceFill([
                'status' => PostStatus::Deleted->value,
                'body' => $empty->document,
                'plain_text' => $empty->plainText,
                'hidden_reason' => null,
                'deleted_at' => $post->deleted_at ?? $now,
                'content_purged_at' => $now,
            ]);
        }
        PostModel::saveTogether($numbered);

        return $images;
    }

    /**
     * @param  list<string>  $ids
     * @param  Closure(DiscussionModel): string  $title  the new title from the one it has now
     */
    private function retitle(array $ids, Closure $title): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $discussions = array_values(DiscussionModel::query()->whereKey($chunk)->get()->all());
            foreach ($discussions as $discussion) {
                $discussion->timestamps = false;
                $discussion->title = mb_substr($title($discussion), 0, DiscussionTitle::MAX_LENGTH);
            }
            DiscussionModel::saveTogether($discussions);
        }
    }

    /**
     * What somebody else's post, or an earlier version of one, holds without the person: null when it neither
     * mentions them nor quotes what named them.
     *
     * @param  array<string, true>  $own
     * @return array<array-key, mixed>|null
     */
    private function withoutPerson(PostModel|PostRevisionModel $row, ErasedPerson $person, array $own): ?array
    {
        $document = $person->isKnown() ? $this->names->redactQuotesOf($row->body, $person, $own) : $row->body;
        $mentions = in_array($person->userId, DocumentReferences::of(new PostBody($row->body, ''))->mentionedAccountIds, true);

        return $mentions || $document !== $row->body ? $document : null;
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
     * the person, in what they embedded themselves. Elsewhere it may be somebody of the same name, and so
     * may a name of one word anywhere: that one stays (forum#202).
     *
     * @param  array<string, true>  $own  the cards their posts show
     */
    private function unnameCards(ErasedPerson $person, array $own): void
    {
        if ($own === []) {
            return;
        }

        foreach (EmbedCardModel::query()->whereNotNull('author_name')->select(['id', 'service', 'embed_id', 'author_name'])->lazyById(self::CHUNK) as $card) {
            if (isset($own[$card->service.' '.$card->embed_id]) && $person->isCalled((string) $card->author_name)) {
                $card->update(['author_name' => null]);
            }
        }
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
