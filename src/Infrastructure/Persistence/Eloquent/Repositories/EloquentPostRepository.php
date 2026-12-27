<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Exceptions\PostNotFoundException;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Domain\ValueObjects\PostNumber;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;

final readonly class EloquentPostRepository implements PostRepositoryInterface
{
    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    public function save(Post $post): void
    {
        $model = PostModel::query()->find($post->id()->value) ?? new PostModel(['id' => $post->id()->value]);
        // The same words: what is stored stays. Its text may have been written again since the post
        // was read (a mentioned person erased, a roll revealed), and this copy would undo it
        $said = $model->exists && $model->body === $post->body()->document
            ? []
            : ['body' => $post->body()->document, 'plain_text' => $post->body()->plainText];

        $model->fill([
            ...$said,
            'discussion_id' => $post->discussionId()->value,
            'number' => $post->number()?->value,
            'author_id' => $post->authorId(),
            'status' => $post->status()->value,
            'published_at' => $post->publishedAt(),
            'edited_at' => $post->editedAt(),
            'deleted_at' => $post->deletedAt(),
            'content_purged_at' => $post->contentPurgedAt(),
            'hidden_reason' => $post->hiddenReason(),
            'character_id' => $post->characterId()?->value,
            'character_removed' => $post->spokeAsRemovedCharacter(),
            'created_at' => $post->createdAt(),
        ])->save();
    }

    public function replacePlainText(PostId $id, string $plainText): void
    {
        $model = PostModel::query()->find($id->value);
        if (! $model instanceof PostModel || $model->plain_text === $plainText) {
            return;
        }

        // Saved through the model, so the site search hears about it
        $model->plain_text = $plainText;
        $model->timestamps = false;
        $model->save();
    }

    public function find(PostId $id): ?Post
    {
        $model = PostModel::query()->find($id->value);

        return $model instanceof PostModel ? $this->toEntity($model) : null;
    }

    public function findOrFail(PostId $id): Post
    {
        return $this->find($id) ?? throw PostNotFoundException::withId($id->value);
    }

    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(PostModel::query()
            ->whereKey(array_map(static fn (PostId $id): string => $id->value, $ids))
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all());
    }

    public function highestNumber(DiscussionId $discussionId): ?PostNumber
    {
        $highest = PostModel::query()->where('discussion_id', $discussionId->value)->max('number');

        return is_numeric($highest) ? new PostNumber((int) $highest) : null;
    }

    public function inDiscussion(DiscussionId $discussionId): array
    {
        return array_values(PostModel::query()
            ->where('discussion_id', $discussionId->value)
            // Pending posts (no number yet) last, in both engines
            ->orderByRaw('CASE WHEN number IS NULL THEN 1 ELSE 0 END')
            ->orderBy('number')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all());
    }

    public function numberedFrom(DiscussionId $discussionId, PostNumber $from, int $limit): array
    {
        return array_values(PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->where('number', '>=', $from->value)
            ->orderBy('number')
            ->limit($limit)
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all());
    }

    public function numberedBetween(DiscussionId $discussionId, PostNumber $from, PostNumber $through): array
    {
        return array_values(PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->whereBetween('number', [$from->value, $through->value])
            ->orderBy('number')
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all());
    }

    public function charactersByNumberOf(DiscussionId $discussionId, string $authorId): array
    {
        $found = [];
        foreach (PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->where('author_id', $authorId)
            ->whereNotNull('number')
            ->orderBy('number')
            ->get(['number', 'character_id']) as $row) {
            $character = $row->getAttribute('character_id');
            $found[(int) $row->getAttribute('number')] = is_string($character) ? $character : null;
        }

        return $found;
    }

    public function removedCharacterNumbersOf(DiscussionId $discussionId, string $authorId): array
    {
        return array_values(array_map(
            intval(...),
            PostModel::query()
                ->where('discussion_id', $discussionId->value)
                ->where('author_id', $authorId)
                ->where('character_removed', true)
                ->whereNotNull('number')
                ->orderBy('number')
                ->pluck('number')
                ->all(),
        ));
    }

    public function firstNumberBetween(DiscussionId $discussionId, PostNumber $from, PostNumber $through): ?PostNumber
    {
        $first = PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->whereBetween('number', [$from->value, $through->value])
            ->min('number');

        return is_numeric($first) ? new PostNumber((int) $first) : null;
    }

    public function withNumbers(DiscussionId $discussionId, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        return array_values(PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->whereIn('number', $numbers)
            ->orderBy('number')
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all());
    }

    public function lastNumbered(DiscussionId $discussionId, PostNumber $from, ?PostNumber $before, int $limit): array
    {
        $query = PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->where('number', '>=', $from->value);
        if ($before instanceof PostNumber) {
            $query->where('number', '<', $before->value);
        }

        return array_values(array_reverse($query
            ->orderByDesc('number')
            ->limit($limit)
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all()));
    }

    public function pendingIn(DiscussionId $discussionId): array
    {
        return array_values(PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->whereNull('number')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PostModel $model): Post => $this->toEntity($model))
            ->all());
    }

    public function idsIn(DiscussionId $discussionId): array
    {
        return array_values(PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): PostId => PostId::fromString(is_string($id) ? $id : ''))
            ->all());
    }

    public function deletedAwaitingPurge(DateTimeImmutable $deletedBefore, int $limit): array
    {
        return array_values(PostModel::query()
            ->where('status', PostStatus::Deleted->value)
            ->whereNull('content_purged_at')
            // Bindings bypass the model's storage zone: converted here
            ->where('deleted_at', '<', $this->timezone->toStorage($deletedBefore)->format('Y-m-d H:i:s'))
            ->orderBy('deleted_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn (mixed $id): PostId => PostId::fromString(is_string($id) ? $id : ''))
            ->all());
    }

    public function authorsIn(DiscussionId $discussionId, PostStatus ...$statuses): array
    {
        $authors = PostModel::query()
            ->where('discussion_id', $discussionId->value)
            ->whereIn('status', array_column($statuses, 'value'))
            ->whereNotNull('author_id')
            ->distinct()
            ->pluck('author_id')
            ->all();

        return array_values(array_map(strtolower(...), array_filter($authors, is_string(...))));
    }

    public function countPublishedBy(string $authorId, int $limit): int
    {
        if ($limit < 1) {
            return 0;
        }

        // Counted over the first rows only: past the limit the number does not matter
        $first = PostModel::query()
            ->where('author_id', strtolower($authorId))
            ->whereIn('status', [PostStatus::Visible->value, PostStatus::Deleted->value])
            ->select('id')
            ->limit($limit)
            ->toBase();

        return DB::query()->fromSub($first, 'published')->count();
    }

    public function delete(PostId $id): void
    {
        // Through the model, so the site search is told
        PostModel::query()->find($id->value)?->delete();
    }

    private function toEntity(PostModel $model): Post
    {
        return new Post(
            id: PostId::fromString($model->id),
            discussionId: DiscussionId::fromString($model->discussion_id),
            number: $model->number === null ? null : new PostNumber($model->number),
            authorId: $model->author_id,
            body: new PostBody($model->body, $model->plain_text),
            status: PostStatus::from($model->status),
            createdAt: $model->created_at->toDateTimeImmutable(),
            publishedAt: $model->published_at?->toDateTimeImmutable(),
            editedAt: $model->edited_at?->toDateTimeImmutable(),
            deletedAt: $model->deleted_at?->toDateTimeImmutable(),
            contentPurgedAt: $model->content_purged_at?->toDateTimeImmutable(),
            hiddenReason: $model->status === PostStatus::Hidden->value ? $model->hidden_reason : null,
            characterId: $model->character_id === null ? null : CharacterId::fromString($model->character_id),
            characterRemoved: $model->character_removed,
        );
    }
}
