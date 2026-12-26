<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Infrastructure\PersonalData\ModerationPersonalDataSource;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

final class ModerationPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ModerationPersonalDataSource::class);
    }

    protected function personalDataTables(): array
    {
        return ['forum_suspensions', 'forum_member_titles', 'forum_moderation_log', 'forum_moderation_told'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $id = $this->accountOf($subject);
        $at = '2026-11-11 10:00:00';
        DB::table('forum_member_titles')->insert(['user_id' => $id, 'title' => $person->firstName, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('forum_suspensions')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'reason' => "{$person->name()} insulta. {$person->email}", 'starts_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => "Su teléfono es {$person->phone}", 'details' => json_encode(['discussion_title' => "Soy {$person->name()}", 'discussion_number' => 4])]);
        $this->aLogEntry(['subject_user_id' => $id, 'action' => 'title_changed', 'details' => json_encode(['from' => null, 'to' => $person->firstName])]);
        $this->aLogEntry(['subject_user_id' => $id, 'action' => 'character_edited', 'details' => json_encode(['character_name' => $person->name()])]);
        $shown = $this->aLogEntry(['moderator_id' => $id, 'action' => 'post_shown']);
        DB::table('forum_moderation_told')->insert(['entry_id' => $shown, 'user_id' => $id, 'created_at' => $at]);
        // About somebody else's post, in a discussion of the person that is gone or was renamed since
        $gone = (string) Str::uuid();
        $this->aLogEntry(['subject_user_id' => $id, 'discussion_id' => $gone, 'action' => 'discussion_deleted', 'details' => json_encode(['discussion_title' => "Mesa de {$person->name()}", 'discussion_number' => 3])]);
        $this->aLogEntry(['subject_user_id' => $this->anAccount()->id, 'discussion_id' => $gone, 'details' => json_encode(['discussion_title' => "Mesa de {$person->name()}"])]);
        $this->aLogEntry(['action' => 'discussion_renamed', 'discussion_id' => $gone, 'details' => json_encode(['from' => "Mesa de {$person->name()}", 'to' => 'Mesa nueva'])]);
        $this->aLogEntry(['action' => 'discussion_merged', 'details' => json_encode(['to_title' => "Escribid a {$person->normalisedEmail()}", 'to_number' => 3])]);
    }

    public function test_the_copy_tells_the_reasons_the_person_was_given_and_never_the_others(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $id = $this->accountOf($subject);
        DB::table('forum_suspensions')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'suspended_by' => $this->anAccount()->id, 'reason' => 'Insultos', 'starts_at' => '2026-11-11 10:00:00', 'created_at' => '2026-11-11 10:00:00', 'updated_at' => '2026-11-11 10:00:00']);
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Lo denunció Luis']);
        $this->aLogEntry(['subject_user_id' => $id, 'action' => 'report_resolved', 'reason' => 'Lo denunció Luis']);
        $this->aLogEntry(['moderator_id' => $id, 'subject_user_id' => $this->anAccount()->id, 'action' => 'post_edited', 'reason' => 'Lo denunció Marta']);

        $export = $this->personalDataSource()->exportFor($subject);
        $all = json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Insultos', (string) $all);
        $this->assertStringNotContainsString('Luis', (string) $all);
        $this->assertStringNotContainsString('Marta', (string) $all);
        $this->assertStringNotContainsString('report_resolved', (string) $all);
        $this->assertSame([['action' => 'post_hidden', 'has_reason' => true]], array_map(static fn (array $entry): array => ['action' => $entry['action'], 'has_reason' => $entry['has_reason']], $export->data['about_you']));
        $this->assertSame(['post_edited'], array_column($export->data['done_by_you'], 'action'));
    }

    public function test_the_copy_has_the_reasons_written_for_the_person_to_read(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $id = $this->accountOf($subject);
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Está repetido.', 'details' => json_encode(['for_author' => true])]);
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Lo denunció Luis']);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertEqualsCanonicalizing(['Está repetido.', null], array_column($export->data['about_you'], 'reason'));
        $this->assertStringContainsString('Motivo: Está repetido.', (string) json_encode($export->records, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Luis', (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE));
    }

    public function test_the_copy_says_until_when_each_thing_is_kept(): void
    {
        app()->setLocale('es');
        $this->travelTo('2027-01-15 12:00:00');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $id = $this->accountOf($subject);
        $others = $this->anAccount()->id;
        foreach ([['2026-11-01', '2026-11-08', null], ['2026-12-01', '2027-12-01', '2026-12-05'], ['2026-12-10', null, null], ['2027-01-10', '2027-01-20', null]] as [$starts, $ends, $lifted]) {
            DB::table('forum_suspensions')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'reason' => 'Insultos', 'starts_at' => $starts.' 10:00:00', 'ends_at' => $ends === null ? null : $ends.' 10:00:00', 'lifted_at' => $lifted === null ? null : $lifted.' 10:00:00', 'created_at' => $starts.' 10:00:00', 'updated_at' => $starts.' 10:00:00']);
        }
        $post = $this->aPlaceOfOthers()->id()->value;
        DB::table('forum_posts')->where('id', $post)->update(['status' => 'hidden', 'author_id' => $id]);
        $this->aLogEntry(['subject_user_id' => $id, 'moderator_id' => $others, 'post_id' => $post, 'created_at' => '2026-12-20 10:00:00']);
        $this->aLogEntry(['subject_user_id' => $id, 'moderator_id' => $others, 'action' => 'post_edited', 'created_at' => '2026-12-21 10:00:00']);
        $this->aLogEntry(['subject_user_id' => $others, 'moderator_id' => $id, 'action' => 'post_edited', 'created_at' => '2026-12-22 10:00:00']);

        $told = function () use ($subject): array {
            $data = $this->personalDataSource()->exportFor($subject)->data;

            return array_map(static fn (string $part): array => array_map(static fn (array $thing): array => [$thing['kept'], $thing['kept_until']], $data[$part]), ['suspensions', 'about_you', 'done_by_you']);
        };

        $this->assertSame([
            [['until', '2029-11-08'], ['until', '2029-12-05'], ['suspended', null], ['suspended', null]],
            [['hidden', '2029-12-20'], ['until', '2029-12-21']],
            [['until', '2029-12-22']],
        ], $told());
        $text = (string) json_encode($this->personalDataSource()->exportFor($subject)->records, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Se guarda hasta el 08/11/2029', $text);
        $this->assertStringContainsString('Se guarda hasta el 20/12/2029, o más tiempo mientras siga oculto', $text);
        $this->assertStringContainsString('Se guarda mientras la suspensión siga en vigor, y después 3 años más', $text);

        // Switched off or unreadable: no day is made up
        foreach (['no_end' => FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::InternalLogs), 'unknown' => FakeRetentionPolicy::failing()] as $kept => $policy) {
            $this->app->instance(RetentionPolicyInterface::class, $policy);
            $this->assertSame([array_fill(0, 4, [$kept, null]), array_fill(0, 2, [$kept, null]), [[$kept, null]]], $told());
        }
        $this->assertStringContainsString('Ahora mismo no se puede saber', (string) json_encode($this->personalDataSource()->exportFor($subject)->records, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_copy_says_until_when_it_is_kept_that_they_were_told(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $id = $this->accountOf($subject);
        // Somebody else's discussion they had written in, still hidden, and something shown again
        [$discussion] = $this->aDiscussion($this->aCategory(), authorId: $this->anAccount()->id);
        DB::table('forum_discussions')->where('id', $discussion->id()->value)->update(['is_hidden' => true]);
        $hidden = $this->aLogEntry(['action' => 'discussion_hidden', 'discussion_id' => $discussion->id()->value, 'created_at' => '2026-12-20 10:00:00']);
        $shown = $this->aLogEntry(['action' => 'post_shown', 'created_at' => '2026-12-21 10:00:00']);
        // Delivered days later: the row goes with its entry, so the entry's date counts
        foreach ([$hidden, $shown] as $entry) {
            DB::table('forum_moderation_told')->insert(['entry_id' => $entry, 'user_id' => $id, 'created_at' => '2026-12-28 10:00:00']);
        }
        $told = fn (): array => array_map(static fn (array $notice): array => [$notice['action'], $notice['kept'], $notice['kept_until']], $this->personalDataSource()->exportFor($subject)->data['told']);

        $this->assertEqualsCanonicalizing([['discussion_hidden', 'hidden', '2029-12-20'], ['post_shown', 'until', '2029-12-21']], $told());
        $text = (string) json_encode($this->personalDataSource()->exportFor($subject)->records, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Te llegó el aviso. Se guarda hasta el 21/12/2029', $text);
        $this->assertStringContainsString('Te llegó el aviso. Se guarda hasta el 20/12/2029, o más tiempo mientras siga oculto', $text);

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $this->assertSame([['unknown', null], ['unknown', null]], array_map(static fn (array $notice): array => array_slice($notice, 1), $told()));

        $this->assertContains('Avisos que te llegaron de la moderación', array_map(static fn (PersonalDataCategoryDTO $category): string => $category->label, $this->personalDataSource()->describe()));
    }

    public function test_the_log_keeps_what_was_done_without_its_words(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $id = $this->accountOf($subject);
        [$discussion] = $this->aDiscussion($this->aCategory(), authorId: $id);
        $moderator = $this->anAccount()->id;
        $moved = $this->aLogEntry(['action' => 'discussion_moved', 'subject_user_id' => $id, 'moderator_id' => $moderator, 'discussion_id' => $discussion->id()->value, 'reason' => 'Ana no lee las normas', 'details' => json_encode(['discussion_title' => 'Sesión del viernes', 'discussion_number' => 1, 'from' => 'General', 'to' => 'Rol'])]);
        $gone = $this->aLogEntry(['action' => 'discussion_deleted', 'subject_user_id' => $id, 'discussion_id' => (string) Str::uuid(), 'details' => json_encode(['discussion_title' => 'Mi casa', 'posts' => 3])]);

        $this->personalDataSource()->eraseFor($subject);

        $row = DB::table('forum_moderation_log')->where('id', $moved)->sole();
        $this->assertNull($row->reason);
        $this->assertSame($moderator, $row->moderator_id);
        $this->assertSame($id, $row->subject_user_id);
        $this->assertEquals(['discussion_title' => 'Sesión del viernes', 'discussion_number' => 1, 'from' => 'General', 'to' => 'Rol', 'erased' => true], json_decode((string) $row->details, true));
        $this->assertEquals(['discussion_title' => null, 'posts' => 3, 'erased' => true], json_decode((string) DB::table('forum_moderation_log')->where('id', $gone)->value('details'), true));
    }

    public function test_titles_nobody_reads_go_from_the_log_and_a_second_erasure_changes_nothing(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $id = $this->accountOf($subject);
        $category = $this->aCategory();
        [$waiting] = $this->aDiscussion($category, authorId: $id, needsApproval: true, title: 'Nunca aprobado');
        [$hidden] = $this->aDiscussion($category, authorId: $id, title: 'Vivo en la calle Mayor');
        DB::table('forum_discussions')->where('id', $hidden->id()->value)->update(['is_hidden' => true]);
        $this->aLogEntry(['subject_user_id' => $id, 'discussion_id' => $waiting->id()->value, 'action' => 'discussion_pinned', 'details' => json_encode(['discussion_title' => 'Nunca aprobado'])]);
        $this->aLogEntry(['subject_user_id' => $id, 'discussion_id' => $hidden->id()->value, 'action' => 'discussion_hidden', 'details' => json_encode(['discussion_title' => 'Vivo en la calle Mayor'])]);
        // About somebody else's post in it
        $this->aLogEntry(['subject_user_id' => $this->anAccount()->id, 'discussion_id' => $hidden->id()->value, 'details' => json_encode(['discussion_title' => 'Vivo en la calle Mayor'])]);

        $this->personalDataSource()->eraseFor($subject);

        $after = DB::table('forum_moderation_log')->orderBy('id')->pluck('details', 'id')->all();
        foreach ($after as $details) {
            $this->assertNull(json_decode((string) $details, true)['discussion_title']);
        }

        DB::table('forum_discussions')->where('id', $waiting->id()->value)->delete();
        $this->personalDataSource()->eraseFor($subject);
        $this->assertSame($after, DB::table('forum_moderation_log')->orderBy('id')->pluck('details', 'id')->all());
    }
}
