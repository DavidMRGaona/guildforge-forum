<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Content\Nodes\ImageNode;
use Modules\Forum\Application\Content\Nodes\MentionNode;
use Modules\Forum\Application\Content\Nodes\PostQuoteNode;
use Modules\Forum\Application\Content\Rendering\DocumentRenderer;
use Modules\Forum\Application\Content\Rendering\RenderContext;
use Modules\Forum\Application\Content\Rendering\RollView;
use Modules\Forum\Application\Contracts\PostImageStorageInterface;
use Modules\Forum\Domain\Entities\DiceRoll;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Repositories\DiceRollRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\AccountId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\DiscussionModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostRevisionModel;

/**
 * Everything the person wrote in the forum, whatever its state: seen, hidden (with the reason they
 * were told), awaiting approval, or deleted and not emptied yet. With the earlier versions they
 * wrote, their images and what their dice said, hidden rolls included since they threw them.
 *
 * A discussion they may no longer read goes by its number, unless its title is the one they wrote.
 *
 * Never other people's words or names: a quotation says there was one, a mention that somebody was
 * mentioned. A version moderation wrote is not the person's; the post says moderation edited it.
 */
final readonly class PostsExport
{
    private const int CHUNK = 500;

    public function __construct(
        private DocumentRenderer $documents,
        private DiceRollRepositoryInterface $rolls,
        private PostImageStorageInterface $images,
        private PlaceNames $places,
        private PersonalDataText $text,
    ) {}

    public function of(string $userId): PersonalDataExportDTO
    {
        $data = ['discussions' => [], 'posts' => []];
        $records = [];

        $started = [];
        $titled = [];
        $discussions = DiscussionModel::query()->where('author_id', $userId)->orderBy('created_at')->orderBy('id')->get(['id', 'number', 'title', 'created_at']);
        $named = $this->places->discussions($userId, $this->namedByModeration($userId));
        foreach ($discussions as $discussion) {
            $place = $named[strtolower($discussion->id)] ?? ['number' => $discussion->number, 'title' => $discussion->title];
            $titled[strtolower($discussion->id)] = $place;
            $data['discussions'][] = ['number' => $place['number'], 'title' => $place['title'], 'started_at' => $this->text->iso($discussion->created_at)];
            PersonalDataText::add($started, PlaceNames::label($place), $this->text->when($discussion->created_at));
        }
        if ($started !== []) {
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.posts.discussions_record'), $started);
        }

        // In the order they were written; read by chunks, so a person with thousands does not hold them twice
        $ids = PostModel::query()->where('author_id', $userId)->orderBy('created_at')->orderBy('id')->pluck('id');
        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            foreach ($this->read($chunk, $userId, $titled) as [$post, $record]) {
                $data['posts'][] = $post;
                $records[] = $record;
            }
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    /**
     * The person's discussions whose title is not theirs: the ones moderation renamed, and the ones
     * it split off from another. Those open with a post that left another discussion, and no others
     * do: a merge adds posts after the ones there were, and a first post is never split off.
     *
     * @return list<string>
     */
    private function namedByModeration(string $userId): array
    {
        $ids = DB::table('forum_discussions as discussions')
            ->where('discussions.author_id', $userId)
            ->where(static fn (Builder $named): Builder => $named
                ->where('discussions.title_by_moderation', true)
                ->orWhereExists(static fn (Builder $split): Builder => $split
                    ->from('forum_posts as posts')
                    ->join('forum_post_redirects as redirects', 'redirects.post_id', '=', 'posts.id')
                    ->whereColumn('posts.discussion_id', 'discussions.id')
                    ->where('posts.number', 1)))
            ->pluck('discussions.id');

        return array_values(array_filter($ids->all(), is_string(...)));
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @param  array<string, array{number: int|null, title: string|null}>  $titled  the discussions the person started
     * @return iterable<array{array<string, mixed>, PersonalDataRecordDTO}>
     */
    private function read(Collection $ids, string $userId, array $titled): iterable
    {
        $posts = PostModel::query()->whereKey($ids->all())->get()->keyBy('id');
        $revisions = PostRevisionModel::query()->whereIn('post_id', $ids->all())->orderBy('number')->get()->groupBy('post_id');
        $places = [...$this->places->discussions($userId, array_values(array_filter($posts->pluck('discussion_id')->unique()->all(), is_string(...)))), ...$titled];
        $rolls = $this->rolls->ofPosts(array_values(array_filter($ids->all(), is_string(...))));
        $characters = DB::table('forum_characters')->whereIn('id', $posts->pluck('character_id')->filter()->unique()->all())->pluck('name', 'id');
        $documents = [...$posts->pluck('body')->all(), ...$revisions->flatten(1)->pluck('body')->all()];
        $own = $this->ownAmongQuoted($documents, $userId);

        foreach ($ids as $id) {
            $post = $posts->get($id);
            if (! $post instanceof PostModel) {
                continue;
            }

            $place = $places[strtolower($post->discussion_id)] ?? null;
            $label = PlaceNames::label($place);
            $versions = $this->versions($post, $revisions->get($post->id) ?? new Collection, $rolls[$post->id] ?? [], $own, $userId);
            $said = $this->words($post->body, $rolls[$post->id] ?? [], $own, $userId);
            $images = $this->images($post->body);
            $character = $post->character_id === null ? null : ($characters[$post->character_id] ?? null);
            $status = PostStatus::from($post->status);

            yield [
                [
                    'discussion_number' => $place['number'] ?? null,
                    'discussion_title' => $place['title'] ?? null,
                    'number' => $post->number,
                    'status' => $status->value,
                    'text' => $said,
                    'character' => $character,
                    'images' => $images,
                    'written_at' => $this->text->iso($post->created_at),
                    'edited_at' => $this->text->iso($post->edited_at),
                    'edited_by_moderation' => $versions['moderated'],
                    'hidden_reason' => $post->hidden_reason,
                    'earlier_versions' => $versions['data'],
                ],
                $this->record($post, $status, $label, $said, is_string($character) ? $character : null, $images, $versions),
            ];
        }
    }

    /**
     * @param  list<string>  $images
     * @param  array{moderated: bool, data: list<array{text: string, written_at: string|null}>, fields: array<string, string>}  $versions
     */
    private function record(PostModel $post, PostStatus $status, string $label, string $said, ?string $character, array $images, array $versions): PersonalDataRecordDTO
    {
        $field = static fn (string $name): string => __('forum::personal_data.posts.fields.'.$name);
        $fields = [
            $field('written_at') => $this->text->when($post->created_at),
            $field('status') => __('forum::personal_data.posts.statuses.'.$status->value),
            $field('text') => $this->text->text($said),
        ];
        if ($character !== null) {
            $fields[$field('character')] = $character;
        }
        if ($images !== []) {
            $fields[$field('images')] = implode("\n", $images);
        }
        if ($post->edited_at !== null) {
            $fields[$field('edited_at')] = $this->text->when($post->edited_at);
        }
        if ($versions['moderated']) {
            $fields[$field('edited_by_moderation')] = $this->text->yesNo(true);
        }
        if ($post->hidden_reason !== null) {
            $fields[$field('hidden_reason')] = $post->hidden_reason;
        }

        return new PersonalDataRecordDTO(
            $post->number === null ? $label : __('forum::personal_data.places.post', ['place' => $label, 'number' => $post->number]),
            [...$fields, ...$versions['fields']],
        );
    }

    /**
     * The versions the person wrote before the current one. Each revision keeps the words it
     * replaced and who wrote the ones that came after.
     *
     * @param  Collection<int, PostRevisionModel>  $revisions
     * @param  list<DiceRoll>  $rolls
     * @param  array<string, true>  $own
     * @return array{moderated: bool, data: list<array{text: string, written_at: string|null}>, fields: array<string, string>}
     */
    private function versions(PostModel $post, Collection $revisions, array $rolls, array $own, string $userId): array
    {
        $writer = $userId;
        $at = $post->created_at;
        $moderated = false;
        $data = [];
        $fields = [];
        foreach ($revisions as $revision) {
            if ($writer === $userId) {
                $text = $this->words($revision->body, $rolls, $own, $userId);
                $data[] = ['text' => $text, 'written_at' => $this->text->iso($at)];
                PersonalDataText::add($fields, __('forum::personal_data.posts.fields.earlier_version', ['date' => $this->text->when($at)]), $this->text->text($text));
            }
            $writer = $revision->editor_id === null ? null : strtolower($revision->editor_id);
            $at = $revision->created_at;
            $moderated = $moderated || $writer !== $userId;
        }

        return ['moderated' => $moderated, 'data' => $data, 'fields' => $fields];
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<DiceRoll>  $rolls
     * @param  array<string, true>  $own
     */
    private function words(array $document, array $rolls, array $own, string $userId): string
    {
        $views = [];
        foreach ($rolls as $roll) {
            // Whoever threw it sees what it said; one somebody else threw stays secret while it is
            $views[$roll->id] = $roll->rolledBy !== null && strtolower($roll->rolledBy) === $userId ? RollView::seenBy($roll, false, false) : RollView::of($roll);
        }

        return $this->documents->toText($this->withoutOthers($document, $own), new RenderContext(rolls: $views));
    }

    /**
     * The document with other people's words and names left out.
     *
     * @param  array<array-key, mixed>  $node
     * @param  array<string, true>  $own  the person's posts among the quoted ones
     * @return array<array-key, mixed>
     */
    private function withoutOthers(array $node, array $own): array
    {
        $type = $node['type'] ?? null;
        $attributes = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        if ($type === (new PostQuoteNode)->name() && ! isset($own[strtolower(is_string($attributes['postId'] ?? null) ? $attributes['postId'] : '')])) {
            return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => __('forum::personal_data.posts.others_quote')]]];
        }
        if ($type === (new MentionNode)->name()) {
            return ['type' => 'text', 'text' => __('forum::personal_data.posts.mention')];
        }

        if (is_array($node['content'] ?? null)) {
            $node['content'] = array_map(fn (mixed $child): mixed => is_array($child) ? $this->withoutOthers($child, $own) : $child, $node['content']);
        }

        return $node;
    }

    /**
     * @param  array<array-key, mixed>  $documents
     * @return array<string, true> the quoted posts the person wrote, by id
     */
    private function ownAmongQuoted(array $documents, string $userId): array
    {
        $quote = (new PostQuoteNode)->name();
        $ids = [];
        foreach ($documents as $document) {
            foreach (is_array($document) ? ($this->documents->attributesOf($document, [$quote])[$quote] ?? []) : [] as $attributes) {
                $id = AccountId::normalize(is_string($attributes['postId'] ?? null) ? $attributes['postId'] : '');
                if ($id !== null) {
                    $ids[$id] = true;
                }
            }
        }

        $own = [];
        foreach (array_chunk(array_keys($ids), self::CHUNK) as $chunk) {
            foreach (PostModel::query()->whereKey($chunk)->where('author_id', $userId)->pluck('id') as $id) {
                $own[strtolower((string) $id)] = true;
            }
        }

        return $own;
    }

    /**
     * Where the images of the post can be seen.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<string>
     */
    private function images(array $document): array
    {
        $image = (new ImageNode)->name();
        $addresses = [];
        foreach ($this->documents->attributesOf($document, [$image])[$image] ?? [] as $attributes) {
            $path = ImageNode::storedPath($attributes);
            $address = $path === null ? null : $this->images->url($path);
            if ($address !== null) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }
}
