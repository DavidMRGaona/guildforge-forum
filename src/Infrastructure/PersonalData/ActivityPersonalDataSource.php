<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Infrastructure\Services\EloquentDiscussionReads;
use Modules\Forum\Infrastructure\Services\EloquentFollows;
use Modules\Forum\Infrastructure\Services\EloquentPostLikes;

/**
 * What only matters to the person: what they liked, follow and have read, and whether posting
 * follows a discussion. Exported without saying whose the liked posts are. All of it is deleted.
 */
final class ActivityPersonalDataSource extends AccountPersonalDataSource
{
    public const string KEY = 'forum.activity';

    private const array TABLES = [
        EloquentPostLikes::TABLE,
        EloquentFollows::DISCUSSIONS,
        EloquentFollows::CATEGORIES,
        EloquentFollows::PREFERENCES,
        EloquentDiscussionReads::DISCUSSIONS,
        EloquentDiscussionReads::CATEGORIES,
    ];

    public function __construct(
        private readonly PlaceNames $places,
        private readonly PersonalDataText $text,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('forum::personal_data.activity.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('forum::personal_data.activity.category'),
            __('forum::personal_data.activity.purpose'),
            PersonalDataLegalBasis::Contract,
        )];
    }

    public function accountsLeftBehind(): array
    {
        $ids = [];
        foreach (self::TABLES as $table) {
            $ids = [...$ids, ...DB::table($table)
                ->join('users', 'users.id', '=', "{$table}.user_id")
                ->whereNotNull('users.anonymized_at')
                ->whereNull('users.bot_key')
                ->distinct()
                ->pluck("{$table}.user_id")
                ->all()];
        }

        return array_values(array_unique(array_filter($ids, is_string(...))));
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $likes = DB::table(EloquentPostLikes::TABLE.' as likes')
            ->join('forum_posts as posts', 'posts.id', '=', 'likes.post_id')
            ->where('likes.user_id', $userId)
            ->orderBy('likes.created_at')
            ->orderBy('likes.post_id')
            ->get(['posts.discussion_id', 'posts.number', 'likes.created_at']);
        $follows = DB::table(EloquentFollows::DISCUSSIONS)->where('user_id', $userId)->orderBy('updated_at')->orderBy('discussion_id')->get(['discussion_id', 'level', 'updated_at']);
        $reads = DB::table(EloquentDiscussionReads::DISCUSSIONS)->where('user_id', $userId)->orderBy('read_at')->orderBy('discussion_id')->get(['discussion_id', 'last_read_number', 'read_at']);
        $categoryFollows = DB::table(EloquentFollows::CATEGORIES)->where('user_id', $userId)->orderBy('created_at')->orderBy('category_id')->get(['category_id', 'created_at']);
        $categoryReads = DB::table(EloquentDiscussionReads::CATEGORIES)->where('user_id', $userId)->orderBy('marked_read_at')->orderBy('category_id')->get(['category_id', 'marked_read_at']);
        $autoFollow = DB::table(EloquentFollows::PREFERENCES)->where('user_id', $userId)->value('auto_follow');

        $discussions = $this->places->discussions($userId, $this->ids([...$likes->pluck('discussion_id'), ...$follows->pluck('discussion_id'), ...$reads->pluck('discussion_id')]));
        $categories = $this->places->categories($userId, $this->ids([...$categoryFollows->pluck('category_id'), ...$categoryReads->pluck('category_id')]));

        $data = ['likes' => [], 'followed_discussions' => [], 'read_discussions' => [], 'followed_categories' => [], 'read_categories' => []];
        $records = [];

        $fields = [];
        foreach ($likes as $like) {
            $place = $discussions[strtolower((string) $like->discussion_id)] ?? null;
            $at = PersonalDataText::stored($like->created_at);
            $data['likes'][] = [...$this->place($place), 'post_number' => $like->number === null ? null : (int) $like->number, 'liked_at' => $this->text->iso($at)];
            PersonalDataText::add($fields, __('forum::personal_data.places.post', ['place' => PlaceNames::label($place), 'number' => (int) $like->number]), $this->text->when($at));
        }
        $records = $this->listed($records, 'likes', $fields);

        $fields = [];
        foreach ($follows as $follow) {
            $place = $discussions[strtolower((string) $follow->discussion_id)] ?? null;
            $at = PersonalDataText::stored($follow->updated_at);
            $data['followed_discussions'][] = [...$this->place($place), 'level' => (string) $follow->level, 'since' => $this->text->iso($at)];
            PersonalDataText::add($fields, PlaceNames::label($place), __('forum::personal_data.activity.levels.'.($follow->level === 'following' ? 'following' : 'normal'), ['date' => $this->text->when($at)]));
        }
        $records = $this->listed($records, 'followed_discussions', $fields);

        $fields = [];
        foreach ($reads as $read) {
            $place = $discussions[strtolower((string) $read->discussion_id)] ?? null;
            $at = PersonalDataText::stored($read->read_at);
            $data['read_discussions'][] = [...$this->place($place), 'read_through' => (int) $read->last_read_number, 'read_at' => $this->text->iso($at)];
            PersonalDataText::add($fields, PlaceNames::label($place), __('forum::personal_data.activity.read_through', ['number' => (int) $read->last_read_number, 'date' => $this->text->when($at)]));
        }
        $records = $this->listed($records, 'read_discussions', $fields);

        $fields = [];
        foreach ($categoryFollows as $follow) {
            $name = $categories[strtolower((string) $follow->category_id)] ?? null;
            $at = PersonalDataText::stored($follow->created_at);
            $data['followed_categories'][] = ['category' => $name, 'since' => $this->text->iso($at)];
            PersonalDataText::add($fields, $name ?? __('forum::personal_data.places.unknown_category'), $this->text->when($at));
        }
        $records = $this->listed($records, 'followed_categories', $fields);

        $fields = [];
        foreach ($categoryReads as $read) {
            $name = $categories[strtolower((string) $read->category_id)] ?? null;
            $at = PersonalDataText::stored($read->marked_read_at);
            $data['read_categories'][] = ['category' => $name, 'read_at' => $this->text->iso($at)];
            PersonalDataText::add($fields, $name ?? __('forum::personal_data.places.unknown_category'), $this->text->when($at));
        }
        $records = $this->listed($records, 'read_categories', $fields);

        if ($autoFollow !== null) {
            $data['follows_after_posting'] = (bool) $autoFollow;
            $records = $this->listed($records, 'preferences', [__('forum::personal_data.activity.auto_follow') => $this->text->yesNo((bool) $autoFollow)]);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('user_id', $userId)->delete();
        }

        return PersonalDataErasureDTO::erased();
    }

    /**
     * @param  list<PersonalDataRecordDTO>  $records
     * @param  array<string, string>  $fields
     * @return list<PersonalDataRecordDTO>
     */
    private function listed(array $records, string $kind, array $fields): array
    {
        return $fields === [] ? $records : [...$records, new PersonalDataRecordDTO(__("forum::personal_data.activity.records.{$kind}"), $fields)];
    }

    /**
     * @param  array{number: int|null, title: string|null}|null  $place
     * @return array{discussion_number: int|null, discussion_title: string|null}
     */
    private function place(?array $place): array
    {
        return ['discussion_number' => $place['number'] ?? null, 'discussion_title' => $place['title'] ?? null];
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<string>
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_map(static fn (mixed $id): string => is_string($id) ? strtolower($id) : '', $ids)));
    }
}
