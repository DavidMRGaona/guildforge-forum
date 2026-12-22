<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PersonalData;

use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Infrastructure\PersonalData\CharactersPersonalDataSource;
use Modules\Forum\Tests\Support\RecordingFileReleaser;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class CharactersPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(CharactersPersonalDataSource::class);
    }

    protected function personalDataTables(): array
    {
        return ['forum_characters'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $id = $this->accountOf($subject);
        $speaking = $this->aCharacterOf($id, $person->name());
        $unused = $this->aCharacterOf($id, $person->firstName);
        foreach ([$speaking, $unused] as $character) {
            DB::table('forum_characters')->where('id', $character->id()->value)->update(['description' => "{$person->email} {$person->phone}", 'portrait_path' => 'forum/characters/2026/11/'.Str::uuid().'.webp']);
        }
        DB::table('forum_posts')->where('id', $this->aPlaceOfOthers()->id()->value)->update(['author_id' => $id, 'character_id' => $speaking->id()->value]);
    }

    public function test_only_the_characters_that_speak_in_a_post_stay_and_their_portraits_are_let_go(): void
    {
        $files = new RecordingFileReleaser;
        $this->app->instance(MediaFileReleaserInterface::class, $files);
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        $portraits = DB::table('forum_characters')->pluck('portrait_path')->all();

        $this->personalDataSource()->eraseFor($subject);

        $row = DB::table('forum_characters')->sole();
        $this->assertSame('Personaje sin nombre', $row->name);
        $this->assertTrue((bool) $row->retirement_locked);
        $this->assertEqualsCanonicalizing($portraits, $files->released);
    }
}
