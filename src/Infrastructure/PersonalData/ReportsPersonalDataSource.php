<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Enums\ReportReason;

/**
 * The reports the person made, and what others wrote when reporting them.
 *
 * Their copy holds the ones they made, never about whom nor what moderation decided. The ones
 * about them are not in it, not even that there are any, and describe() says so: in a small
 * category, knowing that somebody reported may be knowing who. How long reports are kept is said
 * there too, in general, so the copy never tells which ones are settled.
 *
 * Erasing deletes the settled ones they made. An open one goes on without them or their words,
 * since the post still waits for moderation. The notes others wrote about their posts go once
 * settled: an open one keeps its note until then, and the nightly cleaning takes it away.
 */
final class ReportsPersonalDataSource extends AccountPersonalDataSource
{
    public const string KEY = 'forum.reports';

    private const string TABLE = 'forum_reports';

    public function __construct(
        private readonly ErasedPeople $people,
        private readonly PersonalDataText $text,
        private readonly ModerationKept $kept,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('forum::personal_data.reports.label');
    }

    public function describe(): array
    {
        $kept = '. '.$this->kept->reports();

        return [
            new PersonalDataCategoryDTO(
                __('forum::personal_data.reports.made'),
                __('forum::personal_data.reports.made_purpose').$kept,
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            new PersonalDataCategoryDTO(
                __('forum::personal_data.reports.received'),
                __('forum::personal_data.reports.received_purpose').$kept,
                PersonalDataLegalBasis::LegitimateInterests,
            ),
        ];
    }

    public function accountsLeftBehind(): array
    {
        $made = DB::table(self::TABLE.' as reports')
            ->join('users', 'users.id', '=', 'reports.reporter_id')
            ->whereNotNull('users.anonymized_at')
            ->distinct()
            ->pluck('reports.reporter_id')
            ->all();
        $received = DB::table(self::TABLE.' as reports')
            ->join('forum_posts as posts', 'posts.id', '=', 'reports.post_id')
            ->join('users', 'users.id', '=', 'posts.author_id')
            ->whereNotNull('users.anonymized_at')
            ->whereNull('users.bot_key')
            ->whereNotNull('reports.note')
            ->whereNotNull('reports.resolution')
            ->whereColumn('reports.created_at', '<=', 'users.anonymized_at')
            ->distinct()
            ->pluck('posts.author_id')
            ->all();

        return array_values(array_unique(array_filter([...$made, ...$received], is_string(...))));
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $field = static fn (string $name): string => __('forum::personal_data.reports.fields.'.$name);
        $data = [];
        $records = [];
        foreach (DB::table(self::TABLE)->where('reporter_id', $userId)->orderBy('created_at')->orderBy('id')->get(['reason', 'note', 'created_at']) as $report) {
            $at = PersonalDataText::stored($report->created_at);
            $note = is_string($report->note) ? $report->note : null;
            $data[] = ['reason' => (string) $report->reason, 'note' => $note, 'created_at' => $this->text->iso($at)];
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.reports.record'), [
                $field('reason') => __('forum::messages.reports.reasons.'.(ReportReason::tryFrom((string) $report->reason) ?? ReportReason::Other)->value),
                $field('note') => $this->text->text($note),
                $field('created_at') => $this->text->when($at),
            ]);
        }

        return $data === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(['reports' => $data], $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        DB::table(self::TABLE)->where('reporter_id', $userId)->whereNotNull('resolution')->delete();
        DB::table(self::TABLE)->where('reporter_id', $userId)->update(['reporter_id' => null, 'note' => null]);

        $this->people->find($userId)->until(DB::table(self::TABLE), 'created_at')
            ->whereNotNull('note')
            ->whereNotNull('resolution')
            ->whereIn('post_id', static fn (Builder $posts): Builder => $posts->select('id')->from('forum_posts')->where('author_id', $userId))
            ->update(['note' => null]);

        // Nothing left here is found by the account any more
        return PersonalDataErasureDTO::erased();
    }
}
