<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\SuspensionModel;

/**
 * What moderation decided about the person: their suspensions, their title and the moderation log.
 * And, for whoever moderated, what they did, never to whom.
 *
 * Their copy holds the reasons they were told (a suspension's). Of the rest of the log, what was done
 * and when, and whether a reason was written, never the reason: it may name who reported. That their
 * posts were reported is left out too (ReportsPersonalDataSource says so).
 *
 * Erasing deletes the title and takes away the words, not the facts: what was done, when and to which
 * account, which leads to nobody any more. The titles it copies of their discussions no longer name them.
 * What they did as a moderator stays as it is.
 */
final class ModerationPersonalDataSource extends AccountPersonalDataSource
{
    public const string KEY = 'forum.moderation';

    /** Set in a log entry whose words were taken away, so the log says why it is short */
    public const string ERASED = 'erased';

    private const string TITLES = 'forum_member_titles';

    private const int CHUNK = 500;

    public function __construct(
        private readonly ErasedPeople $people,
        private readonly PersonalDataText $text,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('forum::personal_data.moderation.label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __('forum::personal_data.moderation.category'),
                __('forum::personal_data.moderation.purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            new PersonalDataCategoryDTO(
                __('forum::personal_data.moderation.done'),
                __('forum::personal_data.moderation.done_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
        ];
    }

    public function accountsLeftBehind(): array
    {
        $titled = DB::table(self::TITLES.' as titles')
            ->join('users', 'users.id', '=', 'titles.user_id')
            ->whereNotNull('users.anonymized_at')
            ->pluck('titles.user_id')
            ->all();
        $suspended = DB::table('forum_suspensions as suspensions')
            ->join('users', 'users.id', '=', 'suspensions.user_id')
            ->whereNotNull('users.anonymized_at')
            ->whereColumn('suspensions.created_at', '<=', 'users.anonymized_at')
            ->where('suspensions.reason', '!=', $this->removedReason())
            ->distinct()
            ->pluck('suspensions.user_id')
            ->all();
        $logged = DB::table('forum_moderation_log as log')
            ->join('users', 'users.id', '=', 'log.subject_user_id')
            ->whereNotNull('users.anonymized_at')
            ->whereNull('users.bot_key')
            ->whereColumn('log.created_at', '<=', 'users.anonymized_at')
            ->where(static fn (Builder $left): Builder => $left
                ->whereNull('log.details')
                ->orWhereRaw('CAST(log.details AS TEXT) NOT LIKE ?', ['%"'.self::ERASED.'"%']))
            ->distinct()
            ->pluck('log.subject_user_id')
            ->all();

        return array_values(array_unique(array_filter([...$titled, ...$suspended, ...$logged], is_string(...))));
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $field = static fn (string $name): string => __('forum::personal_data.moderation.fields.'.$name);
        $data = ['title' => null, 'suspensions' => [], 'about_you' => [], 'done_by_you' => []];
        $records = [];

        $title = DB::table(self::TITLES)->where('user_id', $userId)->first(['title', 'updated_at']);
        if ($title !== null) {
            $since = PersonalDataText::stored($title->updated_at);
            $data['title'] = ['title' => (string) $title->title, 'since' => $this->text->iso($since)];
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.moderation.records.title'), [
                $field('title') => (string) $title->title,
                $field('since') => $this->text->when($since),
            ]);
        }

        foreach (SuspensionModel::query()->where('user_id', $userId)->orderBy('starts_at')->orderBy('id')->get() as $suspension) {
            $data['suspensions'][] = [
                'reason' => $suspension->reason,
                'starts_at' => $this->text->iso($suspension->starts_at),
                'ends_at' => $this->text->iso($suspension->ends_at),
                'lifted_at' => $this->text->iso($suspension->lifted_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.moderation.records.suspension'), [
                $field('reason') => $suspension->reason,
                $field('starts_at') => $this->text->when($suspension->starts_at),
                $field('ends_at') => $suspension->ends_at === null ? __('forum::personal_data.moderation.no_end') : $this->text->when($suspension->ends_at),
                $field('lifted_at') => $this->text->when($suspension->lifted_at),
            ]);
        }

        $about = [];
        $done = [];
        foreach (DB::table('forum_moderation_log')->where('subject_user_id', $userId)->where('action', '!=', ModerationAction::ReportResolved->value)->orderBy('created_at')->orderBy('id')->get(['action', 'reason', 'created_at']) as $entry) {
            $at = PersonalDataText::stored($entry->created_at);
            $hasReason = $entry->reason !== null;
            $data['about_you'][] = ['action' => (string) $entry->action, 'at' => $this->text->iso($at), 'has_reason' => $hasReason];
            PersonalDataText::add($about, $this->happened((string) $entry->action, $this->text->when($at)), __('forum::personal_data.moderation.'.($hasReason ? 'with_reason' : 'without_reason')));
        }
        foreach (DB::table('forum_moderation_log')->where('moderator_id', $userId)->orderBy('created_at')->orderBy('id')->get(['action', 'created_at']) as $entry) {
            $at = PersonalDataText::stored($entry->created_at);
            $data['done_by_you'][] = ['action' => (string) $entry->action, 'at' => $this->text->iso($at)];
            PersonalDataText::add($done, $this->happened((string) $entry->action, $this->text->when($at)), __('forum::personal_data.moderation.done_by_you'));
        }
        if ($about !== []) {
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.moderation.records.about_you'), $about);
        }
        if ($done !== []) {
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.moderation.records.done_by_you'), $done);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $person = $this->people->find($userId);
        DB::table(self::TITLES)->where('user_id', $userId)->delete();
        $person->until(SuspensionModel::query()->where('user_id', $userId), 'created_at')
            ->where('reason', '!=', $this->removedReason())
            ->toBase()
            ->update(['reason' => $this->removedReason()]);

        $person->until(ModerationLogModel::query()->where('subject_user_id', $userId), 'created_at')
            ->lazyById(self::CHUNK)
            ->each(function (ModerationLogModel $entry) use ($person): void {
                $details = $this->withoutWords($entry, $person);
                if ($entry->reason !== null || $details !== $entry->details) {
                    $entry->forceFill(['reason' => null, 'details' => $details])->save();
                }
            });

        $this->unnameTitles($person);

        $left = DB::table('forum_suspensions')->where('user_id', $userId)->exists()
            || DB::table('forum_moderation_log')->where('subject_user_id', $userId)->orWhere('moderator_id', $userId)->exists();

        return $left ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::erased();
    }

    /**
     * What a log entry keeps besides what was done: numbers, dates and the categories a discussion
     * moved between. A discussion's title stays while the discussion does, since everybody reads it.
     *
     * @return array<string, mixed>
     */
    private function withoutWords(ModerationLogModel $entry, ErasedPerson $person): array
    {
        $details = $entry->details ?? [];
        unset($details['character_name'], $details['to_title']);
        if (in_array($entry->action, [ModerationAction::DiscussionRenamed->value, ModerationAction::TitleChanged->value], true)) {
            unset($details['from'], $details['to']);
        }

        $title = $details['discussion_title'] ?? null;
        if (is_string($title)) {
            $details['discussion_title'] = $entry->discussion_id !== null && DB::table('forum_discussions')->where('id', $entry->discussion_id)->exists()
                ? $person->redact($title)
                : null;
        }

        return [...$details, self::ERASED => true];
    }

    /**
     * The log copies titles as they were when something was done, about anybody's posts and after
     * the discussion itself is gone or renamed. The ones of the person's discussions no longer name
     * them; those of other people's are other people's words, as the discussions themselves.
     */
    private function unnameTitles(ErasedPerson $person): void
    {
        if (! $person->isKnown()) {
            return;
        }

        [$ids, $numbers] = $this->discussionsOf($person->userId);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $this->redactDetails(ModerationLogModel::query()->whereIn('discussion_id', $chunk), ['discussion_title', 'from', 'to'], $person);
        }

        // Where posts went is told by number and title in the entry of the discussion they left
        $moves = ModerationLogModel::query()->whereIn('action', [ModerationAction::DiscussionSplit->value, ModerationAction::DiscussionMerged->value]);
        $this->redactDetails($moves, ['to_title'], $person, static fn (array $details): bool => isset($numbers[(int) ($details['to_number'] ?? 0)]));
    }

    /**
     * The discussions the person started: the ones there are, and the ones the log tells were theirs.
     *
     * @return array{list<string>, array<int, true>} their ids and their numbers
     */
    private function discussionsOf(string $userId): array
    {
        $numbers = DB::table('forum_discussions')->where('author_id', $userId)->pluck('number', 'id')->all();
        $gone = ModerationLogModel::query()
            ->where('subject_user_id', $userId)
            ->whereNotNull('discussion_id')
            ->where(static fn (EloquentBuilder $entry): EloquentBuilder => $entry
                ->where('action', 'like', 'discussion_%')
                ->orWhere('action', ModerationAction::PostRejected->value))
            ->get(['discussion_id', 'action', 'details']);
        foreach ($gone as $entry) {
            // A rejected post is about its author, and the discussion was theirs when it went with it
            if ($entry->action !== ModerationAction::PostRejected->value || ($entry->details['whole_discussion'] ?? false) === true) {
                $numbers[(string) $entry->discussion_id] ??= $entry->details['discussion_number'] ?? null;
            }
        }

        return [array_map(strval(...), array_keys($numbers)), array_fill_keys(array_map(intval(...), array_filter($numbers, is_numeric(...))), true)];
    }

    /**
     * @param  EloquentBuilder<ModerationLogModel>  $entries
     * @param  list<string>  $keys
     * @param  (Closure(array<string, mixed>): bool)|null  $only
     */
    private function redactDetails(EloquentBuilder $entries, array $keys, ErasedPerson $person, ?Closure $only = null): void
    {
        foreach ($entries->whereNotNull('details')->select(['id', 'details'])->lazyById(self::CHUNK) as $entry) {
            $details = $entry->details ?? [];
            if ($only instanceof Closure && ! $only($details)) {
                continue;
            }

            foreach ($keys as $key) {
                if (is_string($details[$key] ?? null)) {
                    $details[$key] = $person->redact($details[$key]);
                }
            }
            if ($details !== $entry->details) {
                $entry->update(['details' => $details]);
            }
        }
    }

    /** Suspensions always have a reason: this one says it was taken away */
    private function removedReason(): string
    {
        return __('forum::personal_data.moderation.removed_reason');
    }

    private function happened(string $action, string $at): string
    {
        $known = ModerationAction::tryFrom($action);

        return __('forum::personal_data.moderation.happened', [
            // An action of a version since removed is told as such, never by its key
            'action' => $known instanceof ModerationAction ? __('forum::messages.moderation.actions.'.$known->value) : __('forum::personal_data.moderation.other_action'),
            'date' => $at,
        ]);
    }
}
