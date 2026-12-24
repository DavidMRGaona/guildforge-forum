<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Modules\Forum\Application\Contracts\ForumCountersInterface;
use Modules\Forum\Application\Contracts\ForumSettingsInterface;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\ForumServiceProvider;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentCategoryRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentDiscussionRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentPostRepository;
use Modules\Forum\Infrastructure\Services\EloquentForumCounters;
use Modules\Forum\Infrastructure\Services\ForumSettings;
use Tests\Support\Modules\ModuleTestCase;

final class ModuleBootsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_module_is_enabled_and_its_provider_is_loaded(): void
    {
        $module = $this->findModule('forum');

        $this->assertNotNull($module);
        $this->assertTrue($module->isEnabled());
        $this->assertNotNull($this->app->getProvider(ForumServiceProvider::class));
    }

    public function test_manifest_names_the_module_and_stores_utc(): void
    {
        /** @var array{name: string, displayName: string, repository: string, requires: array{core: string}, storesUtc: bool} $manifest */
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../module.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('forum', $manifest['name']);
        $this->assertSame('Foro', $manifest['displayName']);
        $this->assertSame('DavidMRGaona/guildforge-forum', $manifest['repository']);
        // The site notifications and the props of the subject-discussion slot came with 3.54,
        // the seeders run with the module's provider in 3.55.4, the menu badges in 3.56 and the
        // frame-src origins of the embedded players in 3.57, and the searchable tree of
        // FormSelect for the category pickers in 3.69, the public profile sections and stats in 3.79,
        // the profile card (ProfileCardServiceInterface, ThrottleWhereListed) in 3.81, and the
        // activity contract (ActivitySourceInterface, ActivityPublisherInterface) in 3.86, and the
        // media library's hidden usages and ShowsMediaPreviews in 3.90, and the unused files a
        // source conceals (ConcealsUnusedMediaFiles) in 3.91, the bots
        // (BotInterface, BotsInterface) in 3.94, and the «Bot» label (BotBadge) in 3.96, and the
        // core's private messages (MessagingLinksInterface, UserBlocksInterface, /mensajes) in 3.100
        $this->assertSame('^3.125.0', $manifest['requires']['core']);
        $this->assertTrue($manifest['storesUtc']);
    }

    public function test_the_domain_interfaces_are_bound_to_their_implementations(): void
    {
        $this->assertInstanceOf(EloquentCategoryRepository::class, app(CategoryRepositoryInterface::class));
        $this->assertInstanceOf(EloquentDiscussionRepository::class, app(DiscussionRepositoryInterface::class));
        $this->assertInstanceOf(EloquentPostRepository::class, app(PostRepositoryInterface::class));
        $this->assertInstanceOf(EloquentForumCounters::class, app(ForumCountersInterface::class));
        $this->assertInstanceOf(ForumSettings::class, app(ForumSettingsInterface::class));
    }

    public function test_its_tables_carry_the_forum_prefix_and_nothing_of_the_old_bridge(): void
    {
        foreach (['forum_categories', 'forum_discussions', 'forum_posts'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} is missing.");
        }

        $this->assertSame([], array_values(array_filter(
            array_map(static fn (array $table): string => (string) $table['name'], Schema::getTables()),
            static fn (string $name): bool => str_starts_with($name, 'forum_bridge'),
        )));
    }

    public function test_the_tables_of_the_forums_own_private_messages_are_gone(): void
    {
        // Private messages are the core's since forum#177: the forum keeps none of its own
        foreach (['forum_conversations', 'forum_conversation_participants', 'forum_conversation_messages', 'forum_conversation_starts', 'forum_conversation_reports', 'forum_user_blocks'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be gone.");
        }
    }

    public function test_posts_keep_the_document_and_a_plain_text_copy(): void
    {
        $this->assertTrue(Schema::hasColumns('forum_posts', ['body', 'plain_text', 'number', 'status', 'edited_at']));
    }
}
