<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Services;

use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\PostingService;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Filament\Pages\ForumModerationPage;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

final class AccountDirectoryBotsTest extends ModuleTestCase
{
    use BuildsForumContent;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private function botId(): string
    {
        return app(SystemAccountInterface::class)->id();
    }

    public function test_names_of_gives_the_bot_the_site_name_and_follows_it(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('guild_name', 'Club de ejemplo');
        $bot = $this->botId();
        $person = UserModel::factory()->create(['name' => 'Ana', 'display_name' => 'Ana P.']);
        $directory = app(AccountDirectoryInterface::class);

        $names = $directory->namesOf([$bot, $person->id]);
        $this->assertSame('Club de ejemplo', $names[$bot]);
        $this->assertSame('Ana P.', $names[strtolower($person->id)]);
        $this->assertCount(2, $names);

        $settings->set('guild_name', 'Otro club');
        $this->assertSame('Otro club', $directory->namesOf([strtoupper($bot)])[$bot]);
    }

    public function test_avatars_of_includes_the_bot(): void
    {
        $bot = $this->botId();
        $this->assertSame([], app(AccountDirectoryInterface::class)->avatarsOf([$bot]));

        DB::table('users')->where('id', $bot)->update(['avatar_public_id' => 'bots/club']);

        $this->assertSame([$bot => 'bots/club'], app(AccountDirectoryInterface::class)->avatarsOf([$bot]));
    }

    public function test_the_bot_is_neither_active_nor_mentionable_nor_named_publicly(): void
    {
        $bot = $this->botId();
        $person = UserModel::factory()->create();
        $directory = app(AccountDirectoryInterface::class);

        $this->assertNull($directory->active($bot));
        $this->assertSame([strtolower($person->id)], $directory->mentionable([$bot, $person->id]));
        $this->assertSame([], $directory->withPublicName([$bot]));
        $this->assertSame([], $directory->publicNamesOf([$bot]));
    }

    public function test_an_automatic_discussion_shows_the_site_name_as_author_and_in_versions(): void
    {
        app(SettingsServiceInterface::class)->set('guild_name', 'Club de ejemplo');
        $category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        [$discussion, $post] = $this->aDiscussion($category, authorId: $this->botId());
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);

        $versions = app(PostingService::class)->versions($moderator, $post->id());

        $this->assertSame('Club de ejemplo', $versions[0]->authorName);

        // A version replaced by the bot's edit names it as editor
        DB::table('forum_post_revisions')->insert([
            'id' => (string) Str::uuid7(),
            'post_id' => $post->id()->value,
            'number' => 1,
            'body' => json_encode(['type' => 'doc', 'content' => []], JSON_THROW_ON_ERROR),
            'plain_text' => 'Antes',
            'editor_id' => $this->botId(),
            'created_at' => now(),
        ]);
        $versions = app(PostingService::class)->versions($moderator, $post->id());
        $this->assertCount(2, $versions);
        $this->assertSame('Club de ejemplo', $versions[1]->authorName);

        $url = '/foro/t/'.(int) $discussion->number().'-'.str($discussion->title()->value)->slug();
        $this->actingAs($moderator)->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('posts.0.authorName', 'Club de ejemplo')->etc());
    }

    public function test_the_moderation_history_names_a_bot_by_the_site_name(): void
    {
        app(SettingsServiceInterface::class)->set('guild_name', 'Club de ejemplo');
        $this->registerOnAdminPanel(pages: [ForumModerationPage::class]);
        $moderator = $this->panelUser(['forum:forum.moderate']);
        $this->actingAs($moderator);
        $entry = ModerationLogModel::query()->create([
            'id' => (string) Str::uuid7(),
            'action' => ModerationAction::PostHidden->value,
            'moderator_id' => strtolower($moderator->id),
            'subject_user_id' => $this->botId(),
            'created_at' => now(),
        ]);

        Livewire::test(ForumModerationPage::class)
            ->set('activeTab', ForumModerationPage::TAB_HISTORY)
            ->assertTableColumnFormattedStateSet('subjectUser.name', 'Club de ejemplo', $entry);
    }

    /**
     * @param  list<string>  $permissionKeys
     */
    private function panelUser(array $permissionKeys): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'tester-'.strtolower(uniqid()), 'display_name' => 'Permissions tester']);
        foreach ($permissionKeys as $key) {
            $permission = PermissionModel::query()->firstOrCreate(
                ['key' => $key],
                ['label' => $key, 'resource' => 'forum', 'action' => 'any', 'module' => 'forum'],
            );
            $role->permissions()->attach($permission->id);
        }
        $user = UserModel::factory()->editor()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
