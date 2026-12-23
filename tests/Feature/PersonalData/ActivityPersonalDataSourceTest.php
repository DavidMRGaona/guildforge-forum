<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Infrastructure\PersonalData\ActivityPersonalDataSource;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class ActivityPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ActivityPersonalDataSource::class);
    }

    protected function personalDataTables(): array
    {
        return ['forum_post_likes', 'forum_discussion_follows', 'forum_category_follows', 'forum_discussion_reads', 'forum_category_reads', 'forum_user_preferences'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $id = $this->accountOf($subject);
        $post = $this->aPlaceOfOthers();
        $discussion = $post->discussionId()->value;
        $category = DB::table('forum_discussions')->where('id', $discussion)->value('category_id');
        $at = '2026-11-11 10:00:00';
        DB::table('forum_post_likes')->insert(['post_id' => $post->id()->value, 'user_id' => $id, 'created_at' => $at]);
        DB::table('forum_discussion_follows')->insert(['user_id' => $id, 'discussion_id' => $discussion, 'level' => 'following', 'updated_at' => $at]);
        DB::table('forum_category_follows')->insert(['user_id' => $id, 'category_id' => $category, 'origin' => 'person', 'created_at' => $at]);
        DB::table('forum_discussion_reads')->insert(['user_id' => $id, 'discussion_id' => $discussion, 'last_read_number' => 1, 'read_at' => $at]);
        DB::table('forum_category_reads')->insert(['user_id' => $id, 'category_id' => $category, 'marked_read_at' => $at]);
        DB::table('forum_user_preferences')->insert(['user_id' => $id, 'auto_follow' => false, 'updated_at' => $at]);
    }

    public function test_a_discussion_the_person_may_not_read_any_more_goes_by_its_number(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $post = $this->aPlaceOfOthers();
        DB::table('forum_post_likes')->insert(['post_id' => $post->id()->value, 'user_id' => $this->accountOf($subject), 'created_at' => '2026-11-11 10:00:00']);
        $this->assertStringContainsString('Sesión del viernes', (string) json_encode($this->personalDataSource()->exportFor($subject)->data, JSON_UNESCAPED_UNICODE));

        DB::table('forum_discussions')->where('id', $post->discussionId()->value)->update(['is_hidden' => true]);

        $export = $this->personalDataSource()->exportFor($subject);
        $this->assertNull($export->data['likes'][0]['discussion_title']);
        $this->assertNotNull($export->data['likes'][0]['discussion_number']);
        $this->assertStringNotContainsString('Sesión del viernes', (string) json_encode($export->records, JSON_UNESCAPED_UNICODE));
    }
}
