<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Infrastructure\PersonalData\ReportsPersonalDataSource;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

final class ReportsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ReportsPersonalDataSource::class);
    }

    protected function personalDataTables(): array
    {
        return ['forum_reports'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $id = $this->accountOf($subject);
        $category = $this->aCategory('c-'.strtolower(Str::random(8)));
        [, $theirs] = $this->aDiscussion($category, authorId: $id);
        $this->aReport($this->aPlaceOfOthers()->id()->value, $id, "Llamadme al {$person->phone}, soy {$person->name()}");
        $this->aReport($this->aPlaceOfOthers()->id()->value, $id, "Escribidme a {$person->email}", resolved: true);
        $this->aReport($theirs->id()->value, null, "{$person->name()} me ha insultado", resolved: true);
    }

    public function test_the_reports_about_the_person_are_never_told(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        [, $theirs] = $this->aDiscussion($this->aCategory(), authorId: $this->accountOf($subject));
        $this->aReport($theirs->id()->value, $this->anAccount()->id, 'Me ha insultado');

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->assertStringContainsString('No salen en tu copia', $this->personalDataSource()->describe()[1]->purpose);
    }

    /** Said in general: a day for each report would tell that it is already settled */
    public function test_it_says_how_long_reports_are_kept_without_a_day_for_each(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $post = $this->aPlaceOfOthers()->id()->value;
        $this->aReport($post, $this->accountOf($subject), 'Es spam');
        $this->aReport($post, $this->accountOf($subject), 'Es spam', resolved: true);
        [$open, $settled] = $this->personalDataSource()->exportFor($subject)->records;
        $this->assertSame(array_keys($open->fields), array_keys($settled->fields));

        $policies = [
            'Una denuncia se guarda hasta que se resuelve, y después 3 años más' => FakeRetentionPolicy::defaults(),
            'Una denuncia se guarda hasta que se resuelve, y después 1 año más' => FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InternalLogs, 1),
            'Las denuncias se guardan sin fecha de fin' => FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::InternalLogs),
            'Ahora mismo no se puede saber cuánto se guardan las denuncias' => FakeRetentionPolicy::failing(),
        ];
        foreach ($policies as $sentence => $policy) {
            $this->app->instance(RetentionPolicyInterface::class, $policy);
            foreach ($this->personalDataSource()->describe() as $category) {
                $this->assertStringEndsWith('. '.$sentence, $category->purpose);
            }
        }
    }

    public function test_an_open_report_goes_on_without_whoever_made_it(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $post = $this->aPlaceOfOthers()->id()->value;
        $open = $this->aReport($post, $this->accountOf($subject), 'Es spam');
        $settled = $this->aReport($post, $this->accountOf($subject), 'Es spam', resolved: true);

        $this->personalDataSource()->eraseFor($subject);

        $row = DB::table('forum_reports')->where('id', $open)->sole();
        $this->assertNull($row->reporter_id);
        $this->assertNull($row->note);
        $this->assertNull($row->resolution);
        $this->assertFalse(DB::table('forum_reports')->where('id', $settled)->exists());
    }

    public function test_an_open_report_about_the_person_keeps_its_note_until_it_is_settled(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        [, $theirs] = $this->aDiscussion($this->aCategory(), authorId: $this->accountOf($subject));
        $report = $this->aReport($theirs->id()->value, null, 'Me ha insultado');

        $this->personalDataSource()->eraseFor($subject);
        $this->assertSame('Me ha insultado', DB::table('forum_reports')->where('id', $report)->value('note'));

        DB::table('forum_reports')->where('id', $report)->update(['resolution' => 'no_action']);
        $this->personalDataSource()->eraseFor($subject);
        $this->assertNull(DB::table('forum_reports')->where('id', $report)->value('note'));
    }

    private function aReport(string $postId, ?string $reporterId, string $note, bool $resolved = false): string
    {
        $id = (string) Str::uuid();
        DB::table('forum_reports')->insert(['id' => $id, 'post_id' => $postId, 'reporter_id' => $reporterId, 'reason' => 'spam', 'note' => $note, 'resolution' => $resolved ? 'no_action' : null, 'resolved_at' => $resolved ? '2026-11-12 10:00:00' : null, 'created_at' => '2026-11-11 10:00:00']);

        return $id;
    }
}
