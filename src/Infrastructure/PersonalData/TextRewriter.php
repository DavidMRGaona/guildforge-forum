<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Closure;
use Modules\Forum\Application\Services\PostRenderer;
use Modules\Forum\Domain\Repositories\DiceRollRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostRevisionModel;

/**
 * Writes posts, and earlier versions of them, again without what names a person (forum#202). In blocks, and
 * in two steps: what they will say is worked out before their discussions are held, which is what takes
 * time, and once they are held it is only written. What changed in between is worked out again.
 */
final readonly class TextRewriter
{
    private const int CHUNK = 500;

    /** How much text is prepared at most: the rest is worked out as it is written, so memory has a limit */
    private const int MAX_PREPARED = 24 * 1024 * 1024;

    public function __construct(
        private PostRenderer $renderer,
        private DiceRollRepositoryInterface $rolls,
    ) {}

    /**
     * What the rows will say, with nothing held. Not all of them when they are too much text to keep.
     *
     * @param  class-string<PostModel>|class-string<PostRevisionModel>  $model
     * @param  list<string>  $ids
     * @param  Closure(PostModel|PostRevisionModel): (array<array-key, mixed>|null)  $document  what each will hold; null when it stays as it is
     * @return array<string, RewrittenText> by id
     */
    public function prepare(string $model, array $ids, Closure $document, ErasedPerson $person): array
    {
        $texts = [];
        $size = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $more = $this->work(array_values($model::query()->whereKey($chunk)->get()->all()), $document, $person);
            $texts += $more;
            $size += array_sum(array_map(static fn (RewrittenText $text): int => $text->size(), $more));
            if ($size >= self::MAX_PREPARED) {
                break;
            }
        }

        return $texts;
    }

    /**
     * Holds the rows, by blocks and in id order, and writes them.
     *
     * @param  class-string<PostModel>|class-string<PostRevisionModel>  $model
     * @param  list<string>  $ids
     * @param  array<string, RewrittenText>  $prepared
     * @param  Closure(PostModel|PostRevisionModel): (array<array-key, mixed>|null)  $document  the same it was prepared with
     * @return list<string> the posts something was taken out of, or out of an earlier version
     */
    public function rewrite(string $model, array $ids, array $prepared, Closure $document, ErasedPerson $person): array
    {
        sort($ids, SORT_STRING);
        $redacted = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $redacted = [...$redacted, ...$this->write($model::heldTogether($chunk), $prepared, $document, $person)];
        }

        return $redacted;
    }

    /**
     * Writes rows already held.
     *
     * @param  list<PostModel>|list<PostRevisionModel>  $rows
     * @param  array<string, RewrittenText>  $prepared
     * @param  Closure(PostModel|PostRevisionModel): (array<array-key, mixed>|null)  $document  the same it was prepared with
     * @return list<string> the posts something was taken out of, or out of an earlier version
     */
    public function write(array $rows, array $prepared, Closure $document, ErasedPerson $person): array
    {
        // Changed since, or not there yet: worked out from what it says now
        $stale = array_values(array_filter($rows, static fn (PostModel|PostRevisionModel $row): bool => ! isset($prepared[$row->id]) || ! $prepared[$row->id]->isOf($row)));
        $texts = $this->work($stale, $document, $person) + $prepared;

        $posts = [];
        $revisions = [];
        $redacted = [];
        foreach ($rows as $row) {
            $text = $texts[$row->id];
            if (! $text->isWritten()) {
                continue;
            }
            if ($text->body !== null) {
                $row->setRawAttributes([...$row->getAttributes(), 'body' => $text->body]);
                $redacted[] = $this->postOf($row);
            }
            $row->plain_text = (string) $text->plainText;
            // Not an edit: nothing in the post says it changed
            $row->timestamps = false;
            if ($row instanceof PostModel) {
                $posts[] = $row;
            } else {
                $revisions[] = $row;
            }
        }
        PostModel::saveTogether($posts);
        PostRevisionModel::saveTogether($revisions);

        return $redacted;
    }

    /**
     * @param  list<PostModel|PostRevisionModel>  $rows
     * @param  Closure(PostModel|PostRevisionModel): (array<array-key, mixed>|null)  $document
     * @return array<string, RewrittenText>
     */
    private function work(array $rows, Closure $document, ErasedPerson $person): array
    {
        $texts = [];
        $documents = [];
        $changes = [];
        $posts = [];
        foreach ($rows as $row) {
            $texts[$row->id] = new RewrittenText(RewrittenText::fingerprint($row), null, null);
            $written = $document($row);
            if ($written !== null) {
                /** @var array<string, mixed> $written */
                $documents[$row->id] = $written;
                $changes[$row->id] = $written !== $row->body;
                $posts[$row->id] = $this->postOf($row);
            }
        }
        if ($documents === []) {
            return $texts;
        }

        $rolls = $this->rolls->ofPosts(array_values(array_unique($posts)));
        $plain = $this->renderer->plainTexts($documents, array_map(static fn (string $postId): array => $rolls[$postId] ?? [], $posts), [$person->userId => $person->anonymousName]);
        foreach ($documents as $id => $written) {
            $texts[$id] = $texts[$id]->saying(
                $changes[$id] ? json_encode($written, JSON_THROW_ON_ERROR) : null,
                mb_substr($plain[$id], 0, PostBody::MAX_PLAIN_TEXT_LENGTH),
            );
        }

        return $texts;
    }

    private function postOf(PostModel|PostRevisionModel $row): string
    {
        return $row instanceof PostModel ? $row->id : $row->post_id;
    }
}
