<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\SuspensionModel;
use Modules\Forum\Infrastructure\Services\ModerationPruner;

/**
 * What moderation decided about the person: their suspensions, their title and the moderation log.
 * And, for whoever moderated, what they did, never to whom.
 *
 * Their copy holds the reasons they were told: a suspension's, and the ones written for them to read
 * (forum#222). Of the rest of the log, what was done and when, and whether a reason was written, never the
 * reason: it may name who reported. That their
 * posts were reported is left out too (ReportsPersonalDataSource says so).
 *
 * Erasing deletes the title and which decisions they were told of, and takes away the words, not the facts: what was done, when and to which
 * account, which leads to nobody any more. The titles it copies of their discussions no longer name them.
 * What they did as a moderator stays as it is.
 *
 * All of it goes once past the period of the site (ModerationPruner), and the copy says when.
 */
final class ModerationPersonalDataSource extends AccountPersonalDataSource
{
    public const string KEY = 'forum.moderation';

    /** Set in a log entry whose words were taken away, so the log says why it is short */
    public const string ERASED = 'erased';

    private const string TITLES = 'forum_member_titles';

    private const string TOLD = 'forum_moderation_told';

    private const int CHUNK = 500;

    public function __construct(
        private readonly ErasedPeople $people,
        private readonly PersonalDataText $text,
        private readonly HiddenByModeration $hidden,
        private readonly ModerationKept $kept,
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
                __('forum::personal_data.moderation.records.told'),
                __('forum::personal_data.moderation.told_purpose'),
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

        // The title of a hidden discussion of theirs, in entries about anybody's posts
        $copied = HiddenByModeration::notLater(DB::table('forum_moderation_log as log')
            ->join('forum_discussions as discussions', 'discussions.id', '=', 'log.discussion_id')
            ->join('users', 'users.id', '=', 'discussions.author_id')
            ->whereNotNull('users.anonymized_at')
            ->whereNull('users.bot_key')
            ->where('discussions.is_hidden', true)
            ->whereColumn('log.created_at', '<=', 'users.anonymized_at')
            ->whereRaw('CAST(log.details AS TEXT) LIKE ?', ['%"discussion_title":"%']), 'discussion_id', 'discussions.id', ModerationAction::DiscussionHidden)
            ->distinct()
            ->pluck('discussions.author_id')
            ->all();

        $told = DB::table(self::TOLD.' as told')
            ->join('users', 'users.id', '=', 'told.user_id')
            ->whereNotNull('users.anonymized_at')
            ->distinct()
            ->pluck('told.user_id')
            ->all();

        return array_values(array_unique(array_filter([...$told, ...$titled, ...$suspended, ...$logged, ...$copied], is_string(...))));
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $field = static fn (string $name): string => __('forum::personal_data.moderation.fields.'.$name);
        $data = ['title' => null, 'suspensions' => [], 'about_you' => [], 'told' => [], 'done_by_you' => []];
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

        $period = $this->kept->period();
        $now = CarbonImmutable::now();
        foreach (SuspensionModel::query()->where('user_id', $userId)->orderBy('starts_at')->orderBy('id')->get() as $suspension) {
            $ended = $suspension->endedAt($now);
            $kept = $this->kept->since($ended ?? $suspension->starts_at, $period, $ended instanceof DateTimeInterface ? null : ModerationKept::SUSPENDED);
            $data['suspensions'][] = [
                'reason' => $suspension->reason,
                'starts_at' => $this->text->iso($suspension->starts_at),
                'ends_at' => $this->text->iso($suspension->ends_at),
                'lifted_at' => $this->text->iso($suspension->lifted_at),
                'kept' => $kept['kept'],
                'kept_until' => $kept['kept_until'],
            ];
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.moderation.records.suspension'), [
                $field('reason') => $suspension->reason,
                $field('starts_at') => $this->text->when($suspension->starts_at),
                $field('ends_at') => $suspension->ends_at === null ? __('forum::personal_data.moderation.no_end') : $this->text->when($suspension->ends_at),
                $field('lifted_at') => $this->text->when($suspension->lifted_at),
                $field('kept') => $kept['text'],
            ]);
        }

        $about = [];
        $done = [];
        $entries = static fn (): EloquentBuilder => ModerationLogModel::query()->orderBy('created_at')->orderBy('id');
        $still = ModerationLogModel::query()
            ->where(static fn (EloquentBuilder $theirs): EloquentBuilder => $theirs->where('subject_user_id', $userId)->orWhere('moderator_id', $userId)
                ->orWhereIn('id', DB::table(self::TOLD)->select('entry_id')->where('user_id', $userId)))
            ->where(ModerationPruner::explainsWhatIsHidden(...))
            ->pluck('id', 'id');
        foreach ($entries()->where('subject_user_id', $userId)->where('action', '!=', ModerationAction::ReportResolved->value)->get(['id', 'action', 'reason', 'details', 'created_at']) as $entry) {
            $hasReason = $entry->reason !== null;
            $told = ($entry->details[ModerationLogEntry::FOR_AUTHOR] ?? false) === true ? $entry->reason : null;
            $kept = $this->kept->since($entry->created_at, $period, $still->has($entry->id) ? ModerationKept::HIDDEN : null);
            $data['about_you'][] = ['action' => $entry->action, 'at' => $this->text->iso($entry->created_at), 'has_reason' => $hasReason, 'reason' => $told, 'kept' => $kept['kept'], 'kept_until' => $kept['kept_until']];
            PersonalDataText::add($about, $this->happened($entry->action, $this->text->when($entry->created_at)), ($told === null
                ? __('forum::personal_data.moderation.'.($hasReason ? 'with_reason' : 'without_reason'))
                : __('forum::personal_data.moderation.told_reason', ['reason' => rtrim($told, '.')])).'. '.$kept['text']);
        }
        foreach ($entries()->where('moderator_id', $userId)->get(['id', 'action', 'created_at']) as $entry) {
            $kept = $this->kept->since($entry->created_at, $period, $still->has($entry->id) ? ModerationKept::HIDDEN : null);
            $data['done_by_you'][] = ['action' => $entry->action, 'at' => $this->text->iso($entry->created_at), 'kept' => $kept['kept'], 'kept_until' => $kept['kept_until']];
            PersonalDataText::add($done, $this->happened($entry->action, $this->text->when($entry->created_at)), __('forum::personal_data.moderation.done_by_you').'. '.$kept['text']);
        }
        // What they were told, about their own things or about a discussion of somebody else they wrote in.
        // It goes with its entry of the log, whose date counts
        $told = [];
        foreach (DB::table(self::TOLD.' as told')
            ->join('forum_moderation_log as log', 'log.id', '=', 'told.entry_id')
            ->where('told.user_id', $userId)
            ->orderBy('told.created_at')->orderBy('told.entry_id')
            ->get(['log.id', 'log.action', 'log.created_at as decided_at', 'told.created_at']) as $notice) {
            $at = PersonalDataText::stored($notice->created_at);
            $kept = $this->kept->since(CarbonImmutable::parse((string) $notice->decided_at), $period, $still->has($notice->id) ? ModerationKept::HIDDEN : null);
            $data['told'][] = ['action' => (string) $notice->action, 'at' => $this->text->iso($at), 'kept' => $kept['kept'], 'kept_until' => $kept['kept_until']];
            PersonalDataText::add($told, $this->happened((string) $notice->action, $this->text->when($at)), __('forum::personal_data.moderation.told').'. '.$kept['text']);
        }
        if ($told !== []) {
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.moderation.records.told'), $told);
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
        DB::table(self::TOLD)->where('user_id', $userId)->delete();
        $person->until(SuspensionModel::query()->where('user_id', $userId), 'created_at')
            ->where('reason', '!=', $this->removedReason())
            ->toBase()
            ->update(['reason' => $this->removedReason()]);

        $hidden = $this->hidden->discussions($person);
        $this->hold($person);
        $person->until(ModerationLogModel::query()->where('subject_user_id', $userId), 'created_at')
            ->lazyById(self::CHUNK)
            ->each(function (ModerationLogModel $entry) use ($person, $hidden): void {
                if (($entry->details[self::ERASED] ?? false) === true) {
                    return;
                }
                $details = $this->withoutWords($entry, $person, $hidden);
                if ($entry->reason !== null || $details !== $entry->details) {
                    $entry->forceFill(['reason' => null, 'details' => $details])->save();
                }
            });

        $this->forgetHiddenTitles($person, $hidden);
        $this->unnameTitles($person);

        $left = DB::table('forum_suspensions')->where('user_id', $userId)->exists()
            || DB::table('forum_moderation_log')->where('subject_user_id', $userId)->orWhere('moderator_id', $userId)->exists();

        return $left ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::erased();
    }

    /**
     * Every entry of the log that may change, once and in id order: they are gone over in several passes,
     * and two erasures at once share the ones about somebody's post in somebody else's discussion (forum#202).
     */
    private function hold(ErasedPerson $person): void
    {
        $ids = ModerationLogModel::query()->where('subject_user_id', $person->userId)->pluck('id')->all();
        $numbers = $this->discussionsOf($person->userId);
        foreach (array_chunk(array_map(strval(...), array_keys($numbers)), self::CHUNK) as $chunk) {
            $ids = [...$ids, ...ModerationLogModel::query()->whereIn('discussion_id', $chunk)->pluck('id')->all()];
        }
        $isInto = $this->into($numbers);
        foreach ($this->moves()->whereNotNull('details')->select(['id', 'details'])->lazyById(self::CHUNK) as $entry) {
            if ($isInto($entry->details ?? [])) {
                $ids[] = $entry->id;
            }
        }

        $ids = array_values(array_unique(array_filter($ids, is_string(...))));
        sort($ids, SORT_STRING);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            ModerationLogModel::query()->whereKey($chunk)->orderBy('id')->lock('for no key update')->pluck('id');
        }
    }

    /**
     * What a log entry keeps besides what was done: numbers, dates and the categories a discussion
     * moved between. A discussion's title stays while people read it there; never the one of a
     * discussion that is gone, still awaits approval or is hidden.
     *
     * @param  array<string, true>  $hidden
     * @return array<string, mixed>
     */
    private function withoutWords(ModerationLogModel $entry, ErasedPerson $person, array $hidden): array
    {
        $details = $entry->details ?? [];
        unset($details['character_name'], $details['to_title']);
        if (in_array($entry->action, [ModerationAction::DiscussionRenamed->value, ModerationAction::TitleChanged->value], true)) {
            unset($details['from'], $details['to']);
        }

        $title = $details['discussion_title'] ?? null;
        if (is_string($title)) {
            $details['discussion_title'] = $entry->discussion_id !== null && ! isset($hidden[strtolower($entry->discussion_id)]) && DB::table('forum_discussions')->where('id', $entry->discussion_id)->where('awaiting_approval', false)->exists()
                ? $person->redact($title)
                : null;
        }

        return [...$details, self::ERASED => true];
    }

    /**
     * The titles of the person's hidden discussions, where the log copies them about anybody's posts.
     *
     * @param  array<string, true>  $hidden
     */
    private function forgetHiddenTitles(ErasedPerson $person, array $hidden): void
    {
        $own = DB::table('forum_discussions')->where('author_id', $person->userId)->where('is_hidden', true)->pluck('number', 'id')
            ->filter(static fn (mixed $number, int|string $id): bool => isset($hidden[strtolower((string) $id)]))
            ->all();
        if ($own === []) {
            return;
        }

        $forget = static fn (): null => null;
        foreach (array_chunk(array_map(strval(...), array_keys($own)), self::CHUNK) as $chunk) {
            $this->changeDetails($person->until(ModerationLogModel::query()->whereIn('discussion_id', $chunk), 'created_at'), ['discussion_title'], $forget);
        }
        $this->changeDetails($person->until($this->moves(), 'created_at'), ['to_title'], $forget, $this->into($own));
    }

    /**
     * Where posts went is told by number and title in the entry of the discussion they left.
     *
     * @return EloquentBuilder<ModerationLogModel>
     */
    private function moves(): EloquentBuilder
    {
        return ModerationLogModel::query()->whereIn('action', [ModerationAction::DiscussionSplit->value, ModerationAction::DiscussionMerged->value]);
    }

    /**
     * @param  array<array-key, mixed>  $numbers
     * @return Closure(array<string, mixed>): bool
     */
    private function into(array $numbers): Closure
    {
        $numbers = array_fill_keys(array_map(intval(...), array_filter($numbers, is_numeric(...))), true);

        return static fn (array $details): bool => isset($numbers[(int) ($details['to_number'] ?? 0)]);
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

        $numbers = $this->discussionsOf($person->userId);
        foreach (array_chunk(array_map(strval(...), array_keys($numbers)), self::CHUNK) as $chunk) {
            $this->changeDetails(ModerationLogModel::query()->whereIn('discussion_id', $chunk), ['discussion_title', 'from', 'to'], $person->redact(...));
        }
        $this->changeDetails($this->moves(), ['to_title'], $person->redact(...), $this->into($numbers));
    }

    /**
     * The discussions the person started: the ones there are, and the ones the log tells were theirs.
     *
     * @return array<array-key, mixed> their numbers by id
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

        return $numbers;
    }

    /**
     * @param  EloquentBuilder<ModerationLogModel>  $entries
     * @param  list<string>  $keys
     * @param  Closure(string): ?string  $change
     * @param  (Closure(array<string, mixed>): bool)|null  $only
     */
    private function changeDetails(EloquentBuilder $entries, array $keys, Closure $change, ?Closure $only = null): void
    {
        foreach ($entries->whereNotNull('details')->select(['id', 'details'])->lazyById(self::CHUNK) as $entry) {
            $details = $entry->details ?? [];
            if ($only instanceof Closure && ! $only($details)) {
                continue;
            }

            foreach ($keys as $key) {
                if (is_string($details[$key] ?? null)) {
                    $details[$key] = $change($details[$key]);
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
