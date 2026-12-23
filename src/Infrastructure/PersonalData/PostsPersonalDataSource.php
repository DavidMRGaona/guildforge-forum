<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Enums\PostStatus;

/**
 * The discussions and posts the person wrote, with their earlier versions, rolls and images
 * (PostsExport, PostsEraser).
 */
final class PostsPersonalDataSource extends AccountPersonalDataSource
{
    public const string KEY = 'forum.posts';

    public function __construct(
        private readonly PostsExport $export,
        private readonly PostsEraser $eraser,
        private readonly ErasedPeople $people,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('forum::personal_data.posts.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('forum::personal_data.posts.category'),
            __('forum::personal_data.posts.purpose'),
            PersonalDataLegalBasis::Contract,
        )];
    }

    public function accountsLeftBehind(): array
    {
        $posts = static fn (): Builder => DB::table('forum_posts as posts')
            ->join('users', 'users.id', '=', 'posts.author_id')
            ->whereNotNull('users.anonymized_at')
            ->whereNull('users.bot_key')
            ->distinct();

        $unread = $posts()->whereNull('posts.content_purged_at')
            ->where(static fn (Builder $state): Builder => $state
                ->whereIn('posts.status', [PostStatus::Pending->value, PostStatus::Deleted->value])
                ->orWhere(static fn (Builder $hidden): Builder => HiddenByModeration::notLater(
                    $hidden->where('posts.status', PostStatus::Hidden->value), 'post_id', 'posts.id', ModerationAction::PostHidden,
                )))
            ->pluck('posts.author_id')
            ->all();
        $inHidden = HiddenByModeration::notMovedLater(HiddenByModeration::notLater(
            $posts()->join('forum_discussions as discussions', 'discussions.id', '=', 'posts.discussion_id')
                ->where('discussions.is_hidden', true)
                ->where('posts.status', PostStatus::Visible->value),
            'discussion_id', 'discussions.id', ModerationAction::DiscussionHidden,
        ), 'posts.id')->pluck('posts.author_id')->all();
        $titled = HiddenByModeration::notLater(
            DB::table('forum_discussions as discussions')
                ->join('users', 'users.id', '=', 'discussions.author_id')
                ->whereNotNull('users.anonymized_at')
                ->whereNull('users.bot_key')
                ->where('discussions.is_hidden', true)
                ->where('discussions.awaiting_approval', false)
                ->where('discussions.title', '!=', PostsEraser::removedTitle()),
            'discussion_id', 'discussions.id', ModerationAction::DiscussionHidden, ModerationAction::DiscussionRenamed,
        )->distinct()->pluck('discussions.author_id')->all();
        $revised = $posts()->join('forum_post_revisions as revisions', 'revisions.post_id', '=', 'posts.id')->pluck('posts.author_id')->all();

        return array_values(array_unique(array_filter([...$unread, ...$inHidden, ...$titled, ...$revised], is_string(...))));
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        return $this->export->of($userId);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $this->eraser->erase($this->people->find($userId));

        // The posts readers see are still there, and name nobody
        $left = DB::table('forum_posts')->where('author_id', $userId)->exists()
            || DB::table('forum_discussions')->where('author_id', $userId)->exists();

        return $left ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::erased();
    }
}
