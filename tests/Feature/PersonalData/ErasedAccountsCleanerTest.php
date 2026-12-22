<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Forum\Console\Commands\CleanErasedAccountsCommand;
use Modules\Forum\ForumServiceProvider;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\CharacterModel;
use Modules\Forum\Infrastructure\PersonalData\AccountPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\ErasedAccountsCleaner;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The nightly cleaning (forum#184): what is left of accounts already anonymized.
 */
final class ErasedAccountsCleanerTest extends ModuleTestCase
{
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_it_erases_what_is_left_of_anonymized_accounts_and_of_nobody_else(): void
    {
        $erased = $this->anAccountWithEverything();
        $present = $this->anAccountWithEverything();
        DB::table('users')->where('id', $erased)->update(['anonymized_at' => now()->addMinute()]);

        $this->app->make(Kernel::class)->registerCommand($this->app->make(CleanErasedAccountsCommand::class));
        $this->artisanCommand('forum:clean-erased-accounts')->expectsOutputToContain('Cleaned 1 anonymized accounts, 0 failures.')->assertSuccessful();

        $this->assertSame([], $this->leftBehind());
        foreach (['forum_post_likes', 'forum_member_titles'] as $table) {
            $this->assertSame([$present], DB::table($table)->pluck('user_id')->all());
        }
        $this->assertSame(['Vive en mi calle'], DB::table('forum_suspensions')->where('user_id', $present)->pluck('reason')->all());
        $this->assertSame(['Motivo retirado'], DB::table('forum_suspensions')->where('user_id', $erased)->pluck('reason')->all());
        $this->assertSame([$present], DB::table('forum_characters')->pluck('owner_id')->all());
        $this->assertSame(1, DB::table('forum_post_revisions')->count());

        $this->assertSame(['cleaned' => 0, 'failed' => 0], app(ErasedAccountsCleaner::class)->clean());
    }

    public function test_an_account_erased_by_the_core_leaves_nothing_to_clean(): void
    {
        $id = $this->anAccountWithEverything();
        foreach ($this->sources() as $source) {
            $source->eraseFor(PersonalDataSubject::forAccount($id));
        }
        DB::table('users')->where('id', $id)->update(['anonymized_at' => now()->addMinute()]);

        $this->assertSame([], $this->leftBehind());
    }

    public function test_one_that_fails_does_not_stop_the_rest_nor_names_anybody_in_the_log(): void
    {
        $failing = $this->anAccountWithEverything();
        $other = $this->anAccountWithEverything();
        DB::table('users')->update(['anonymized_at' => now()->addMinute()]);
        CharacterModel::deleting(static function (CharacterModel $character) use ($failing): void {
            if ($character->owner_id === $failing) {
                throw new RuntimeException('Ana Pérez');
            }
        });
        Log::shouldReceive('warning')->once()->with('[Forum] What is left of an anonymized account could not be erased.', ['user_id' => $failing, 'exception' => RuntimeException::class]);

        $this->assertSame(['cleaned' => 1, 'failed' => 1], app(ErasedAccountsCleaner::class)->clean());

        $this->assertSame([$failing], DB::table('forum_post_likes')->pluck('user_id')->all());
        $this->assertNotContains($other, $this->leftBehind());
    }

    private function anAccountWithEverything(): string
    {
        $id = UserModel::factory()->create()->id;
        $others = $this->aPlaceOfOthers();
        [, $post] = $this->aDiscussion($this->aCategory('c-'.strtolower(Str::random(8))), authorId: $id);
        $at = '2026-11-11 10:00:00';
        DB::table('forum_post_likes')->insert(['post_id' => $others->id()->value, 'user_id' => $id, 'created_at' => $at]);
        DB::table('forum_member_titles')->insert(['user_id' => $id, 'title' => 'Bardo', 'created_at' => $at, 'updated_at' => $at]);
        DB::table('forum_suspensions')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'reason' => 'Vive en mi calle', 'starts_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('forum_reports')->insert(['id' => (string) Str::uuid(), 'post_id' => $post->id()->value, 'reason' => 'spam', 'note' => 'Vive en mi calle', 'resolution' => 'no_action', 'created_at' => $at]);
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Vive en mi calle']);
        $this->aRevision($post->id()->value, self::aBody('Antes')->document, 'Antes', $id);
        $this->aCharacterOf($id);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function leftBehind(): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (AccountPersonalDataSource $source): array => $source->accountsLeftBehind(), $this->sources()))));
    }

    /**
     * @return list<AccountPersonalDataSource>
     */
    private function sources(): array
    {
        return array_map(fn (string $class): AccountPersonalDataSource => $this->app->make($class), ForumServiceProvider::PERSONAL_DATA_SOURCES);
    }
}
