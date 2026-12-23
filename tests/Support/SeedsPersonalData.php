<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Support;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\ValueObjects\PostBody;

/**
 * What the forum keeps of a person, stored as the forum stores it.
 */
trait SeedsPersonalData
{
    use BuildsCharacters;
    use BuildsForumContent;

    /** Somebody else's discussion with a post in it: what the person reads, likes or reports */
    protected function aPlaceOfOthers(): Post
    {
        $category = $this->aCategory('c-'.strtolower(Str::random(8)));

        return $this->aDiscussion($category)[1];
    }

    protected function accountOf(PersonalDataSubject $subject): string
    {
        return $subject->userId() ?? $this->fail('The forum only keeps data of accounts');
    }

    /**
     * @param  list<array<string, mixed>>  $inline
     */
    protected function bodyWith(array $inline, string $text): PostBody
    {
        return new PostBody(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]], $text);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    protected function rewrite(string $postId, array $document, string $text): void
    {
        DB::table('forum_posts')->where('id', $postId)->update(['body' => json_encode($document), 'plain_text' => $text]);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    protected function aRevision(string $postId, array $document, string $text, ?string $editorId = null, int $number = 1): void
    {
        DB::table('forum_post_revisions')->insert(['id' => (string) Str::uuid(), 'post_id' => $postId, 'number' => $number, 'body' => json_encode($document), 'plain_text' => $text, 'editor_id' => $editorId, 'created_at' => '2026-11-11 10:00:00']);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function aLogEntry(array $values): string
    {
        $id = (string) Str::uuid();
        DB::table('forum_moderation_log')->insert(['id' => $id, 'action' => 'post_hidden', 'created_at' => '2026-11-11 10:00:00', ...$values]);

        return $id;
    }

    protected function discussionIdOf(Post|Discussion $thing): string
    {
        return $thing instanceof Post ? $thing->discussionId()->value : $thing->id()->value;
    }
}
