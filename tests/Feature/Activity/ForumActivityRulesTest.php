<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Activity;

use App\Application\Activity\DTOs\ActivityFactDTO;
use App\Application\Activity\Enums\ActivityReadOutcome;
use App\Application\Activity\Services\ActivityReaderInterface;
use App\Application\Modules\Services\ModuleSettingsStoreInterface;
use App\Application\Publications\Services\PublicationSourceRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Activity\ActivityRole;
use App\Domain\Activity\Events\ActivityRecorded;
use App\Infrastructure\Modules\Services\SettingsTableModuleSettingsStore;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\DTOs\SpeakerChoice;
use Modules\Forum\Application\Services\CategoryManager;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\CategorySlug;
use Modules\Forum\Domain\ValueObjects\CategorySubject;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Activity\DiscussionActivitySource;
use Modules\Forum\Infrastructure\Activity\PostActivitySource;
use Modules\Forum\Infrastructure\Jobs\PublishForumActivityJob;
use Modules\Forum\Infrastructure\Services\SettingsStoredForumAccess;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * What the forum reports to the activity contract (forum#151): only what any signed-in member may
 * read, for the person who wrote it, and published again whenever that may have changed.
 */
final class ForumActivityRulesTest extends ModuleTestCase
{
    use BuildsCharacters;
    use BuildsForumContent;
    use UsesUtcStorage;

    private const string POST = 'forum.post';

    private const string DISCUSSION = 'forum.discussion';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $general;

    private UserModel $ana;

    private UserModel $moderator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->ana = UserModel::factory()->create();
        $this->moderator = $this->anAccount('forum:forum.moderate');
    }

    public function test_a_visible_post_counts_for_its_author_when_it_was_published(): void
    {
        [$discussion] = $this->aDiscussion($this->general, '2026-11-10 18:00:00', $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $facts = $this->postFacts($reply);

        $this->assertCount(1, $facts);
        $this->assertSame($this->anaId(), $facts[0]->userId);
        $this->assertSame(ActivityRole::Author, $facts[0]->role);
        $this->assertSame('2026-11-11 09:30:00', $facts[0]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertNull($facts[0]->placement);
        $this->assertSame([], $facts[0]->attributes);
    }

    public function test_the_opening_post_counts_as_a_post_and_its_discussion_for_whoever_opened_it(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, '2026-11-10 18:00:00', $this->anaId());

        $this->assertSame([$this->anaId()], $this->authorsOf($this->postFacts($opening)));

        $facts = $this->discussionFacts($discussion);
        $this->assertSame([$this->anaId()], $this->authorsOf($facts));
        $this->assertSame(ActivityRole::Author, $facts[0]->role);
        $this->assertSame('2026-11-10 18:00:00', $facts[0]->occurredAt->format('Y-m-d H:i:s'));
    }

    public function test_categories_every_signed_in_member_reads_count_and_narrower_ones_do_not(): void
    {
        $accounts = $this->aCategoryFor(CategoryAudience::signedIn(), 'cuentas');
        $members = $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
        $roles = $this->aCategoryFor(CategoryAudience::roles([(string) Str::uuid()]), 'junta');
        $under = $this->aCategoryFor(CategoryAudience::signedIn(), 'bajo-socios', parent: $members);
        $open = $this->aCategoryFor(CategoryAudience::everyone(), 'bajo-general', parent: $this->general);

        foreach ([$accounts, $open] as $counted) {
            [$discussion, $post] = $this->aDiscussion($counted, authorId: $this->anaId());
            $this->assertNotSame([], $this->postFacts($post), $counted->slug()->value);
            $this->assertNotSame([], $this->discussionFacts($discussion), $counted->slug()->value);
        }

        foreach ([$members, $roles, $under] as $restricted) {
            [$discussion, $post] = $this->aDiscussion($restricted, authorId: $this->anaId());
            $this->assertSame([], $this->postFacts($post), $restricted->slug()->value);
            $this->assertSame([], $this->discussionFacts($discussion), $restricted->slug()->value);
        }
    }

    public function test_nothing_counts_while_the_forum_is_a_preview(): void
    {
        [$discussion, $post] = $this->aDiscussion($this->general, authorId: $this->anaId());
        app(ModuleSettingsStoreInterface::class)->store('forum', ['access' => 'preview']);

        $this->assertSame([], $this->postFacts($post));
        $this->assertSame([], $this->discussionFacts($discussion));
        $this->assertSame([], app(PostActivitySource::class)->history(null, 10)->subjects);
        $this->assertSame([], app(DiscussionActivitySource::class)->history(null, 10)->subjects);
    }

    public function test_a_post_pending_approval_counts_once_approved_and_approving_publishes_it(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $pending = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00', needsApproval: true);
        $this->assertSame([], $this->postFacts($pending));

        $this->fakeActivity();
        app(ForumModeration::class)->approve($this->moderator, $pending->id());

        $this->assertPublished(self::POST, $pending->id()->value);
        $this->assertSame([$this->anaId()], $this->authorsOf($this->postFacts($pending)));
    }

    public function test_a_discussion_awaiting_approval_counts_once_approved(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId(), needsApproval: true);
        $this->assertSame([], $this->discussionFacts($discussion));
        $this->assertSame([], $this->postFacts($opening));

        $this->fakeActivity();
        app(ForumModeration::class)->approve($this->moderator, $opening->id());

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertPublished(self::POST, $opening->id()->value);
        $this->assertNotSame([], $this->discussionFacts($discussion));
    }

    public function test_writing_publishes_the_post_and_its_discussion(): void
    {
        $this->fakeActivity();

        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertPublished(self::POST, $opening->id()->value);
        $this->assertPublished(self::POST, $reply->id()->value);
    }

    public function test_hiding_a_post_stops_it_counting_and_showing_it_again_brings_it_back(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->fakeActivity();
        app(ForumModeration::class)->hidePost($this->moderator, $reply->id(), 'Fuera de tema');
        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertSame([], $this->postFacts($reply));

        $this->fakeActivity();
        app(ForumModeration::class)->showPost($this->moderator, $reply->id());
        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertNotSame([], $this->postFacts($reply));
    }

    public function test_a_post_its_author_deleted_stops_counting(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->fakeActivity();
        app(ForumWriter::class)->deletePostByAuthor($reply->id(), new DateTimeImmutable('2026-11-12 10:00:00'));

        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertSame([], $this->postFacts($reply));
    }

    public function test_a_discussion_whose_every_post_was_hidden_stops_counting(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->fakeActivity();
        app(ForumModeration::class)->hidePost($this->moderator, $opening->id(), 'Spam');

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertSame([], $this->discussionFacts($discussion));
    }

    public function test_hiding_a_discussion_publishes_it_with_every_post_and_none_counts(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->fakeActivity();
        app(ForumModeration::class)->hide($this->moderator, $discussion->id(), 'Spam');

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertPublished(self::POST, $opening->id()->value);
        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertSame([], $this->discussionFacts($discussion));
        $this->assertSame([], $this->postFacts($reply));

        $this->fakeActivity();
        app(ForumModeration::class)->show($this->moderator, $discussion->id());

        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertNotSame([], $this->postFacts($reply));
        $this->assertNotSame([], $this->discussionFacts($discussion));
    }

    public function test_moving_a_discussion_to_a_restricted_category_publishes_it_and_it_stops_counting(): void
    {
        $members = $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->fakeActivity();
        app(ForumModeration::class)->move($this->moderator, $discussion->id(), $members->id());

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertPublished(self::POST, $opening->id()->value);
        $this->assertSame([], $this->discussionFacts($discussion));
        $this->assertSame([], $this->postFacts($opening));
    }

    public function test_deleting_a_discussion_publishes_it_with_every_post(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->fakeActivity();
        app(ForumModeration::class)->delete($this->moderator, $discussion->id(), 'Spam');

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertPublished(self::POST, $opening->id()->value);
        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertSame([], $this->discussionFacts($discussion));
        $this->assertSame([], $this->postFacts($reply));
    }

    public function test_merging_publishes_the_discussion_that_goes_and_the_posts_that_move(): void
    {
        [$absorbed, $moved] = $this->aDiscussion($this->general, '2026-11-10 18:00:00', $this->anaId());
        [$into] = $this->aDiscussion($this->general, '2026-11-10 19:00:00', $this->anaId(), title: 'Otra sesión');

        $this->fakeActivity();
        app(ForumModeration::class)->merge($this->moderator, $absorbed->id(), $into->id());

        $this->assertPublished(self::DISCUSSION, $absorbed->id()->value);
        $this->assertPublished(self::POST, $moved->id()->value);
        $this->assertSame([], $this->discussionFacts($absorbed));
        $this->assertNotSame([], $this->postFacts($moved));
    }

    public function test_narrowing_who_reads_a_category_publishes_what_it_holds_in_the_queue(): void
    {
        $sub = $this->aCategoryFor(CategoryAudience::everyone(), 'sub', parent: $this->general);
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        [$inSub, $subOpening] = $this->aDiscussion($sub, authorId: $this->anaId());

        $this->fakeActivity();
        // Its subcategory has to be as narrow first
        $sub->changeAccess(CategoryAudience::associationMembers(), $sub->writeAudience(), $sub->moderators());
        app(CategoryManager::class)->save($sub);
        $this->general->changeAccess(CategoryAudience::associationMembers(), $this->general->writeAudience(), $this->general->moderators());
        app(CategoryManager::class)->save($this->general);

        foreach ([[self::DISCUSSION, $discussion->id()->value], [self::POST, $opening->id()->value], [self::DISCUSSION, $inSub->id()->value], [self::POST, $subOpening->id()->value]] as [$type, $id]) {
            $this->assertPublished($type, $id);
        }
        $this->assertSame([], $this->postFacts($opening));
        $this->assertSame([], $this->discussionFacts($inSub));
    }

    public function test_renaming_a_category_publishes_nothing(): void
    {
        $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->fakeActivity();
        $this->general->rename('General y más', $this->general->slug(), null);
        app(CategoryManager::class)->save($this->general);

        Event::assertNotDispatched(ActivityRecorded::class);
    }

    public function test_a_post_as_a_personal_character_counts_for_whoever_wrote_it(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $character = $this->aCharacterOf($this->anaId());
        $post = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00', characterId: $character->id());

        $this->assertSame([$this->anaId()], $this->authorsOf($this->postFacts($post)));
    }

    public function test_a_post_as_a_shared_character_hides_its_writer_and_never_counts(): void
    {
        $space = $this->aCategoryFor(CategoryAudience::everyone(), 'espacio');
        [$discussion] = $this->aDiscussion($space, authorId: $this->anaId());
        $npc = $this->aSharedCharacterIn($space);
        $post = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00', characterId: $npc->id());

        $this->assertSame([], $this->postFacts($post));
        $this->assertNotContains($post->id()->value, $this->historyIds(app(PostActivitySource::class)));
    }

    /**
     * CharacterService never deletes a shared character with posts (it is retired instead), so
     * this only happens around it, straight through the repository: its posts are told first.
     */
    public function test_a_shared_character_deleted_around_the_service_publishes_its_posts_first(): void
    {
        $space = $this->aCategoryFor(CategoryAudience::everyone(), 'espacio');
        [$discussion] = $this->aDiscussion($space, authorId: $this->anaId());
        $npc = $this->aSharedCharacterIn($space);
        $post = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00', characterId: $npc->id());

        $this->fakeActivity();
        app(CharacterRepositoryInterface::class)->delete($npc->id());

        $this->assertPublished(self::POST, $post->id()->value);
    }

    public function test_what_the_system_account_or_nobody_wrote_never_counts(): void
    {
        $system = app(SystemAccountInterface::class)->id();
        [$byTheSite, $siteOpening] = $this->aDiscussion($this->general, authorId: $system);
        // Without an author: an account erased since, or never one
        [$byNobody, $nobodyOpening] = $this->aDiscussion($this->general);

        $this->assertSame([], $this->postFacts($siteOpening));
        $this->assertSame([], $this->discussionFacts($byTheSite));
        $this->assertSame([], $this->postFacts($nobodyOpening));
        $this->assertSame([], $this->discussionFacts($byNobody));
    }

    public function test_the_not_yet_adopted_system_account_counts_for_nobody(): void
    {
        $old = (string) Str::uuid();
        UserModel::query()->create([
            'id' => $old,
            'name' => 'Club',
            'email' => "forum-system-{$old}@system.invalid",
            'password' => Str::random(64),
        ]);
        app(SettingsServiceInterface::class)->set('forum_system_account_id', $old);
        $this->assertNull(DB::table('users')->where('id', $old)->value('bot_key'));

        [$byOld, $oldOpening] = $this->aDiscussion($this->general, authorId: $old);

        $this->assertSame([], $this->postFacts($oldOpening));
        $this->assertSame([], $this->discussionFacts($byOld));
    }

    public function test_what_any_other_bot_wrote_never_counts_either(): void
    {
        $other = (string) Str::uuid();
        UserModel::query()->create([
            'id' => $other,
            'name' => 'Ayudante',
            'email' => "helper-{$other}@system.invalid",
            'password' => Str::random(64),
        ]);
        $this->assertSame(1, DB::table('users')->where('id', $other)->update(['bot_key' => 'other.helper']));
        $this->assertNotNull(DB::table('users')->where('id', app(SystemAccountInterface::class)->id())->value('bot_key'));

        [$byTheBot, $botOpening] = $this->aDiscussion($this->general, authorId: $other);
        [$byAna, $anaOpening] = $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->assertSame([], $this->postFacts($botOpening));
        $this->assertSame([], $this->discussionFacts($byTheBot));
        $this->assertSame([$anaOpening->id()->value], $this->historyIds(app(PostActivitySource::class)));
        $this->assertSame([$byAna->id()->value], $this->historyIds(app(DiscussionActivitySource::class)));
    }

    public function test_the_history_holds_only_what_counts_and_is_the_same_for_anybody(): void
    {
        $members = $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
        [$counted, $countedOpening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        [$restricted, $restrictedOpening] = $this->aDiscussion($members, authorId: $this->anaId());
        $pending = $this->replyBy($counted, $this->anaId(), '2026-11-11 09:30:00', needsApproval: true);

        $posts = $this->historyIds(app(PostActivitySource::class));
        $discussions = $this->historyIds(app(DiscussionActivitySource::class));

        $this->assertSame([$countedOpening->id()->value], $posts);
        $this->assertSame([$counted->id()->value], $discussions);
        $this->assertNotContains($restrictedOpening->id()->value, $posts);
        $this->assertNotContains($restricted->id()->value, $discussions);
        $this->assertNotContains($pending->id()->value, $posts);

        // A moderator signed in sees more on the pages, never here
        $this->actingAs($this->moderator);
        $this->assertSame($posts, $this->historyIds(app(PostActivitySource::class)));
        $this->assertSame($discussions, $this->historyIds(app(DiscussionActivitySource::class)));
        $this->assertSame([], $this->postFacts($restrictedOpening));
    }

    public function test_an_unreadable_cursor_throws(): void
    {
        foreach ([app(PostActivitySource::class), app(DiscussionActivitySource::class)] as $source) {
            foreach (['nonsense', base64_encode('forum.post:not-an-id'), ''] as $cursor) {
                try {
                    $source->history($cursor, 10);
                    $this->fail("{$source->type()} read the cursor \"{$cursor}\".");
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        // One source's cursor is not the other's
        $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->aDiscussion($this->general, authorId: $this->anaId());
        $cursor = app(PostActivitySource::class)->history(null, 1)->nextCursor;
        $this->assertNotNull($cursor);
        $this->expectException(InvalidArgumentException::class);
        app(DiscussionActivitySource::class)->history($cursor, 1);
    }

    public function test_describe_gives_title_and_address_only_to_whoever_may_read_it(): void
    {
        $accounts = $this->aCategoryFor(CategoryAudience::signedIn(), 'cuentas');
        [$discussion] = $this->aDiscussion($accounts, authorId: $this->anaId(), title: 'Partida del sábado');
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->assertSame([], app(PostActivitySource::class)->describe([$reply->id()->value], null));
        $this->assertSame([], app(DiscussionActivitySource::class)->describe([$discussion->id()->value], null));

        $post = app(PostActivitySource::class)->describe([$reply->id()->value], $this->ana)[$reply->id()->value] ?? null;
        $this->assertNotNull($post);
        $this->assertStringContainsString('Partida del sábado', $post->title);
        $this->assertStringStartsWith('/', (string) $post->url);

        $topic = app(DiscussionActivitySource::class)->describe([strtoupper($discussion->id()->value)], $this->ana)[$discussion->id()->value] ?? null;
        $this->assertNotNull($topic);
        $this->assertSame('Partida del sábado', $topic->title);
        $this->assertStringStartsWith('/', (string) $topic->url);

        app(ForumModeration::class)->hidePost($this->moderator, $reply->id(), 'Spam');
        $this->assertSame([], app(PostActivitySource::class)->describe([$reply->id()->value], $this->ana));
    }

    public function test_ids_are_read_in_lower_case_and_anything_else_has_no_facts(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->assertNotSame([], app(PostActivitySource::class)->facts(strtoupper($opening->id()->value)));
        $this->assertNotSame([], app(DiscussionActivitySource::class)->facts(strtoupper($discussion->id()->value)));
        $this->assertSame([], app(PostActivitySource::class)->facts('not-a-uuid'));
        $this->assertSame([], app(DiscussionActivitySource::class)->facts('42'));
    }

    public function test_the_access_is_read_from_what_is_stored_now_not_from_the_booted_configuration(): void
    {
        [$discussion, $post] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $store = app(ModuleSettingsStoreInterface::class);

        // A worker booted with the forum open, then the panel turned it into a preview
        $store->store('forum', ['access' => 'preview']);
        $this->assertSame('open', config('modules.settings.forum.access'));
        $this->assertSame([], $this->postFacts($post));
        $this->assertSame([], $this->discussionFacts($discussion));

        // And the other way round
        config(['modules.settings.forum.access' => 'preview']);
        $store->store('forum', ['access' => 'open']);
        $this->assertNotSame([], $this->postFacts($post));
    }

    public function test_a_publication_registry_that_cannot_be_read_fails_the_read_instead_of_counting_nothing(): void
    {
        $space = new Category(CategoryId::generate(), 'Espacio', new CategorySlug('espacio'), subject: new CategorySubject('campaign', 'c-1'));
        app(CategoryRepositoryInterface::class)->save($space);
        [, $post] = $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->mock(PublicationSourceRegistryInterface::class, static function (MockInterface $registry): void {
            $registry->shouldReceive('source')->andThrow(new RuntimeException('Registry down'));
        });
        $this->app->forgetScopedInstances();

        $this->assertSame(ActivityReadOutcome::Failed, app(ActivityReaderInterface::class)->facts(self::POST, $post->id()->value)->outcome);
        $this->assertSame(ActivityReadOutcome::Failed, app(ActivityReaderInterface::class)->history(self::DISCUSSION, null, 10)->outcome);
    }

    public function test_a_category_rule_that_cannot_be_read_fails_the_read_instead_of_counting_nothing(): void
    {
        $broken = $this->aCategoryFor(CategoryAudience::everyone(), 'rota');
        [, $post] = $this->aDiscussion($this->general, authorId: $this->anaId());
        DB::table('forum_categories')->where('id', $broken->id()->value)->update(['view_rule' => null]);

        $this->assertSame(ActivityReadOutcome::Failed, app(ActivityReaderInterface::class)->facts(self::POST, $post->id()->value)->outcome);
        // The forum's own pages keep failing closed: the broken category is just left out there
        $this->assertNotContains($broken->id()->value, array_map(static fn (Category $category): string => $category->id()->value, app(CategoryRepositoryInterface::class)->all()));
    }

    public function test_what_someone_without_a_public_name_wrote_as_a_character_is_never_tied_to_them(): void
    {
        $nameless = strtolower((string) UserModel::factory()->create(['display_name' => null])->id);
        $character = $this->aCharacterOf($nameless);
        [$asCharacter, $characterOpening] = $this->aDiscussion($this->general, authorId: $nameless, title: 'Abierto en personaje');
        $this->speakAs($characterOpening, $character->id());
        [$outOfCharacter, $plainOpening] = $this->aDiscussion($this->general, authorId: $nameless, title: 'Abierto sin personaje');
        $inCharacter = $this->replyBy($outOfCharacter, $nameless, '2026-11-11 09:30:00', characterId: $character->id());

        $this->assertSame([], $this->postFacts($characterOpening));
        $this->assertSame([], $this->postFacts($inCharacter));
        $this->assertSame([], $this->discussionFacts($asCharacter));
        $this->assertSame([$nameless], $this->authorsOf($this->postFacts($plainOpening)));
        $this->assertSame([$nameless], $this->authorsOf($this->discussionFacts($outOfCharacter)));

        // A character deleted since still hides them
        app(CharacterRepositoryInterface::class)->delete($character->id());
        $this->assertSame([], $this->postFacts($inCharacter));
    }

    public function test_gaining_or_losing_the_public_name_publishes_what_they_wrote_as_a_character_and_opened(): void
    {
        $user = UserModel::factory()->create(['display_name' => null]);
        $nameless = strtolower((string) $user->id);
        $character = $this->aCharacterOf($nameless);
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $nameless);
        $inCharacter = $this->replyBy($discussion, $nameless, '2026-11-11 09:30:00', characterId: $character->id());
        $plain = $this->replyBy($discussion, $nameless, '2026-11-11 09:40:00');

        $this->fakeActivity();
        $user->update(['display_name' => 'Ana']);

        $this->assertPublished(self::POST, $inCharacter->id()->value);
        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertNotPublished(self::POST, $plain->id()->value);
        $this->assertNotPublished(self::POST, $opening->id()->value);
        $this->assertSame([$nameless], $this->authorsOf($this->postFacts($inCharacter)));

        $this->fakeActivity();
        $user->update(['display_name' => 'Ana María']);
        Event::assertNotDispatched(ActivityRecorded::class);

        $this->fakeActivity();
        $user->update(['display_name' => '  ']);
        $this->assertPublished(self::POST, $inCharacter->id()->value);
        $this->assertSame([], $this->postFacts($inCharacter));
    }

    public function test_splitting_publishes_the_discussion_the_posts_leave(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');

        $this->fakeActivity();
        $new = app(ForumModeration::class)->split($this->moderator, $discussion->id(), [2], 'Tema aparte', $this->general->id());

        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertPublished(self::DISCUSSION, $new->id()->value);
        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertSame([$this->anaId()], $this->authorsOf($this->discussionFacts($new)));
    }

    public function test_changing_the_character_while_editing_publishes_the_post_and_a_text_edit_does_not(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');
        $npc = $this->aSharedCharacterIn($this->general);

        $this->fakeActivity();
        app(ForumWriter::class)->editPost($reply->id(), self::aBody('Otra respuesta'), $this->anaId(), new DateTimeImmutable('2026-11-11 10:00:00'));
        Event::assertNotDispatched(ActivityRecorded::class);

        $this->fakeActivity();
        app(ForumWriter::class)->editPost($reply->id(), self::aBody('Otra respuesta'), $this->anaId(), new DateTimeImmutable('2026-11-11 10:05:00'), SpeakerChoice::as($npc->id()));
        $this->assertPublished(self::POST, $reply->id()->value);
        $this->assertSame([], $this->postFacts($reply));
    }

    public function test_moving_a_category_under_another_parent_publishes_what_it_holds(): void
    {
        // Same audience everywhere: only the parent changes
        $loose = $this->aCategoryFor(CategoryAudience::everyone(), 'suelta');
        [$discussion, $opening] = $this->aDiscussion($loose, authorId: $this->anaId());

        $this->fakeActivity();
        $loose->moveUnder($this->general->id());
        app(CategoryManager::class)->save($loose);

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertPublished(self::POST, $opening->id()->value);
        $this->assertNotSame([], $this->postFacts($opening));
    }

    public function test_stored_settings_that_are_not_json_fail_the_read_instead_of_counting_nothing(): void
    {
        [, $post] = $this->aDiscussion($this->general, authorId: $this->anaId());
        app(ModuleSettingsStoreInterface::class)->store('forum', ['access' => 'open']);
        DB::table('settings')->where('key', SettingsTableModuleSettingsStore::KEY_PREFIX.'forum')->update(['value' => 'not json']);

        $this->assertSame(ActivityReadOutcome::Failed, app(ActivityReaderInterface::class)->facts(self::POST, $post->id()->value)->outcome);
        $this->assertSame(ActivityReadOutcome::Failed, app(ActivityReaderInterface::class)->history(self::POST, null, 10)->outcome);

        DB::table('settings')->where('key', SettingsTableModuleSettingsStore::KEY_PREFIX.'forum')->update(['value' => '42']);
        $this->assertSame(ActivityReadOutcome::Failed, app(ActivityReaderInterface::class)->facts(self::DISCUSSION, $post->discussionId()->value)->outcome);
    }

    public function test_stored_settings_that_cannot_be_read_throw_instead_of_reading_as_a_preview(): void
    {
        $settings = Mockery::mock(SettingsServiceInterface::class);
        $settings->shouldReceive('getStored')->andThrow(new RuntimeException('Database down'));
        $access = new SettingsStoredForumAccess($settings, app(ModuleSettingsStoreInterface::class));

        $this->expectException(RuntimeException::class);
        $access->current();
    }

    #[TestWith(["\t\n \r\v\f"])]
    #[TestWith(["\u{A0}"])]
    #[TestWith([" \u{2003}\u{A0}\t\u{3000}"])]
    public function test_a_public_name_of_nothing_but_blanks_is_no_public_name(string $name): void
    {
        $blank = strtolower((string) UserModel::factory()->create(['display_name' => $name])->id);
        $character = $this->aCharacterOf($blank);
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $blank);
        $this->speakAs($opening, $character->id());
        $inCharacter = $this->replyBy($discussion, $blank, '2026-11-11 09:30:00', characterId: $character->id());

        $this->assertSame([], $this->postFacts($inCharacter));
        $this->assertSame([], $this->discussionFacts($discussion));
    }

    public function test_a_public_name_with_special_spaces_around_it_is_one(): void
    {
        $named = strtolower((string) UserModel::factory()->create(['display_name' => "\u{A0}Ana\u{A0}"])->id);
        [$discussion] = $this->aDiscussion($this->general, authorId: $named);
        $inCharacter = $this->replyBy($discussion, $named, '2026-11-11 09:30:00', characterId: $this->aCharacterOf($named)->id());

        $this->assertSame([$named], $this->authorsOf($this->postFacts($inCharacter)));
    }

    public function test_a_public_name_of_special_spaces_is_told_like_having_none(): void
    {
        $user = UserModel::factory()->create(['display_name' => null]);
        $nameless = strtolower((string) $user->id);
        [$discussion] = $this->aDiscussion($this->general, authorId: $nameless);
        $inCharacter = $this->replyBy($discussion, $nameless, '2026-11-11 09:30:00', characterId: $this->aCharacterOf($nameless)->id());

        // From none to blank nothing changes
        $this->fakeActivity();
        $user->update(['display_name' => "\u{A0}"]);
        Event::assertNotDispatched(ActivityRecorded::class);

        $this->fakeActivity();
        $user->update(['display_name' => 'Ana']);
        $this->assertPublished(self::POST, $inCharacter->id()->value);

        $this->fakeActivity();
        $user->update(['display_name' => "\u{A0}"]);
        $this->assertPublished(self::POST, $inCharacter->id()->value);
    }

    public function test_approving_a_discussion_queues_its_posts(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId(), needsApproval: true);
        Queue::fake();

        app(ForumModeration::class)->approve($this->moderator, $opening->id());

        Queue::assertPushed(PublishForumActivityJob::class, static fn (PublishForumActivityJob $job): bool => $job->scope === PublishForumActivityJob::DISCUSSIONS && $job->ids === [$discussion->id()->value]);
    }

    public function test_publishing_everything_covers_every_discussion_and_post_in_batches(): void
    {
        $members = $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
        $sub = $this->aCategoryFor(CategoryAudience::everyone(), 'sub', parent: $this->general);
        $subjects = [];
        foreach ([$this->general, $members, $sub] as $category) {
            [$discussion, $opening] = $this->aDiscussion($category, authorId: $this->anaId());
            $subjects[] = [self::DISCUSSION, $discussion->id()->value];
            $subjects[] = [self::POST, $opening->id()->value];
            $subjects[] = [self::POST, $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00')->id()->value];
        }

        $this->fakeActivity();
        app(Dispatcher::class)->dispatchSync(new PublishForumActivityJob(PublishForumActivityJob::EVERYTHING));

        foreach ($subjects as [$type, $id]) {
            $this->assertPublished($type, $id);
        }
        Event::assertDispatchedTimes(ActivityRecorded::class, count($subjects));
    }

    public function test_publishing_everything_hands_each_batch_of_discussions_to_a_job_of_its_own(): void
    {
        $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->aDiscussion($this->general, authorId: $this->anaId());
        Queue::fake();

        // Run here: dispatched, the faked queue would only keep it
        app()->call([new PublishForumActivityJob(PublishForumActivityJob::EVERYTHING), 'handle']);

        Queue::assertPushed(PublishForumActivityJob::class, static fn (PublishForumActivityJob $job): bool => $job->scope === PublishForumActivityJob::DISCUSSIONS && count($job->ids) === 2);
        Queue::assertPushed(PublishForumActivityJob::class, 1);
    }

    public function test_a_batch_of_discussions_hands_their_posts_to_batches_of_their_own(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-11-11 09:30:00');
        $this->fakeActivity();
        Queue::fake();

        app()->call([new PublishForumActivityJob(PublishForumActivityJob::DISCUSSIONS, ids: [$discussion->id()->value]), 'handle']);

        $this->assertPublished(self::DISCUSSION, $discussion->id()->value);
        $this->assertNotPublished(self::POST, $opening->id()->value);
        Queue::assertPushed(PublishForumActivityJob::class, static fn (PublishForumActivityJob $job): bool => $job->scope === PublishForumActivityJob::POSTS
            && $job->ids === collect([$opening->id()->value, $reply->id()->value])->sort()->values()->all());
        Queue::assertPushed(PublishForumActivityJob::class, 1);
    }

    public function test_an_unknown_scope_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app()->call([new PublishForumActivityJob('nonsense'), 'handle']);
    }

    private function anaId(): string
    {
        return strtolower((string) $this->ana->id);
    }

    private function replyBy(Discussion $discussion, string $authorId, string $at, bool $needsApproval = false, ?CharacterId $characterId = null): Post
    {
        return app(ForumWriter::class)->reply($discussion->id(), PostId::generate(), $authorId, self::aBody('Respuesta'), new DateTimeImmutable($at), $needsApproval, $characterId);
    }

    /**
     * @return list<ActivityFactDTO>
     */
    private function postFacts(Post $post): array
    {
        return app(PostActivitySource::class)->facts($post->id()->value);
    }

    /**
     * @return list<ActivityFactDTO>
     */
    private function discussionFacts(Discussion $discussion): array
    {
        return app(DiscussionActivitySource::class)->facts($discussion->id()->value);
    }

    /**
     * @param  list<ActivityFactDTO>  $facts
     * @return list<string>
     */
    private function authorsOf(array $facts): array
    {
        return array_map(static fn (ActivityFactDTO $fact): string => $fact->userId, $facts);
    }

    /**
     * @return list<string>
     */
    private function historyIds(PostActivitySource|DiscussionActivitySource $source): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $source->history($cursor, 2);
            foreach ($page->subjects as $subject) {
                $ids[] = $subject->subjectId;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $ids;
    }

    /**
     * Fakes the announcements from now on. The core's publisher is scoped and keeps the
     * dispatcher it was built with, so the one built before is forgotten.
     */
    private function fakeActivity(): void
    {
        Event::fake([ActivityRecorded::class]);
        $this->app->forgetScopedInstances();
    }

    /**
     * Makes the post speak as the character, as if it was written so.
     */
    private function speakAs(Post $post, CharacterId $characterId): void
    {
        DB::table('forum_posts')->where('id', $post->id()->value)->update(['character_id' => $characterId->value]);
    }

    private function assertNotPublished(string $type, string $id): void
    {
        Event::assertNotDispatched(
            ActivityRecorded::class,
            static fn (ActivityRecorded $event): bool => $event->sourceType === $type && $event->subjectId === $id,
        );
    }

    private function assertPublished(string $type, string $id): void
    {
        Event::assertDispatched(
            ActivityRecorded::class,
            static fn (ActivityRecorded $event): bool => $event->sourceType === $type && $event->subjectId === $id,
        );
    }
}
