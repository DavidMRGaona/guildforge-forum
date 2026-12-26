<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Http;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Domain\Forum\Events\ForumDiscussionStarted;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Modules\Forum\Tests\Support\RecordingFileReleaser;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * The moderation menus from the forum, newcomers' posts that wait for approval, and the
 * discussions-per-hour limit.
 */
final class ModerationEndpointsTest extends ModuleTestCase
{
    use BuildsForumContent;
    use UsesUtcStorage;

    private const string MODERATE = 'forum:forum.moderate';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $general;

    private UserModel $author;

    private UserModel $moderator;

    private Discussion $discussion;

    private Post $firstPost;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->author = $this->anAccount();
        $this->moderator = $this->anAccount(self::MODERATE);
        [$this->discussion, $this->firstPost] = $this->aDiscussion($this->general, authorId: strtolower($this->author->id));
    }

    public function test_the_page_offers_the_menu_only_to_its_moderators(): void
    {
        $url = '/foro/t/1-sesion-del-viernes';

        $this->actingAs($this->author)->get($url)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('moderation', null)->where('posts.0.moderationUrl', null));

        $other = $this->aCategoryFor(CategoryAudience::everyone(), 'otra');
        $this->actingAs($this->moderator)->get($url)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('moderation.actionsUrl', route('forum.moderation.discussions', ['discussion' => $this->discussion->id()->value]))
                ->where('moderation.deleteUrl', route('forum.moderation.discussions.destroy', ['discussion' => $this->discussion->id()->value]))
                // Asked for when the dialog opens, never on each visit
                ->missing('moderation.peopleToTell')
                ->where('moderation.peopleToTellUrl', $this->peopleUrl())
                ->where('moderation.moveTargets', [['id' => $other->id()->value, 'name' => 'Otra', 'parentName' => null]])
                ->where('posts.0.moderationUrl', route('forum.moderation.posts', ['post' => $this->firstPost->id()->value]))
                // A moderator may edit anyone's post, never delete it
                ->where('posts.0.canEdit', true)
                ->where('posts.0.canDelete', false));
    }

    public function test_whoever_moderates_a_discussion_asks_who_will_be_told(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        DB::table('forum_posts')->where('id', $reply->id()->value)->update(['author_id' => $this->anAccount()->id]);

        // The moderator is never told
        $this->actingAs($this->moderator)->getJson($this->peopleUrl())->assertOk()->assertExactJson(['starter' => true, 'writers' => 1]);
        $this->actingAs($this->author)->getJson($this->peopleUrl())->assertForbidden();

        $this->act('hide', ['reason' => 'Spam'])->assertOk();
        $this->actingAs($this->author)->getJson($this->peopleUrl())->assertNotFound();
    }

    public function test_asking_who_will_be_told_has_a_limit_that_leaves_the_actions_alone(): void
    {
        $this->actingAs($this->moderator);
        for ($asked = 0; $asked < 30; $asked++) {
            $this->getJson($this->peopleUrl())->assertOk();
        }

        $this->getJson($this->peopleUrl())->assertTooManyRequests();
        $this->act('pin')->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    }

    public function test_each_discussion_action_answers_the_new_state(): void
    {
        $this->act('pin')->assertOk()->assertJsonPath('discussion.isPinned', true);
        $this->act('close', ['reason' => 'Resuelto'])->assertOk()->assertJsonPath('discussion.isClosed', true);
        $this->act('reopen')->assertOk()->assertJsonPath('discussion.isClosed', false);
        $this->act('rename', ['title' => 'Otro título'])->assertOk()
            ->assertJsonPath('discussion.title', 'Otro título')
            ->assertJsonPath('discussion.url', '/foro/t/1-otro-titulo');
        $this->act('hide', ['reason' => 'Spam'])->assertOk()->assertJsonPath('discussion.isHidden', true);
        $this->act('show')->assertOk()->assertJsonPath('discussion.isHidden', false);

        $this->assertSame(6, ModerationLogModel::query()->count());
    }

    public function test_an_action_on_what_is_already_so_is_a_conflict_and_a_refusal_is_unprocessable(): void
    {
        $this->act('reopen')->assertStatus(409);
        $this->act('rename', ['title' => 'x'])->assertUnprocessable()->assertJsonPath('reason', 'title');
        $this->act('move', ['category' => $this->general->id()->value])->assertUnprocessable()->assertJsonPath('reason', 'same_category');
        $this->act('fly')->assertUnprocessable()->assertJsonValidationErrors('action');
    }

    public function test_taking_something_away_without_a_reason_is_refused_and_says_why(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $pending = $this->aReply($this->discussion, '2026-11-10 19:10:00', needsApproval: true);

        $answers = [
            $this->act('hide'),
            $this->actingAs($this->moderator)->deleteJson(route('forum.moderation.discussions.destroy', ['discussion' => $this->discussion->id()->value]), ['confirmed' => true]),
            $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'hide', 'reason' => '   ']),
            $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true]),
            $this->actingAs($this->moderator)->postJson($this->postUrl($pending), ['action' => 'reject']),
            $this->actingAs($this->moderator)->postJson(route('forum.reports.resolve', ['post' => $reply->id()->value]), ['resolution' => 'hidden']),
        ];

        foreach ($answers as $answer) {
            $answer->assertUnprocessable()->assertJsonPath('reason', 'reason_required')->assertJsonPath('message', 'Escribe el motivo. Lo leerá la persona afectada.');
        }
        $this->assertSame(0, ModerationLogModel::query()->count());
        // What takes nothing away needs none
        $this->act('close')->assertOk();
    }

    public function test_moving_through_the_menu(): void
    {
        $other = $this->aCategoryFor(CategoryAudience::everyone(), 'otra');

        $this->act('move', ['category' => $other->id()->value])->assertOk();

        $this->assertTrue(app(DiscussionRepositoryInterface::class)->findOrFail($this->discussion->id())->categoryId()->equals($other->id()));
    }

    public function test_who_does_not_moderate_is_forbidden_and_who_cannot_read_gets_not_found(): void
    {
        $this->postJson($this->actionsUrl(), ['action' => 'pin'])->assertUnauthorized();
        $this->act('pin', as: $this->author)->assertForbidden();

        $this->act('hide', ['reason' => 'Spam'])->assertOk();
        $this->act('pin', as: $this->author)->assertNotFound();
    }

    public function test_deleting_needs_the_box_ticked(): void
    {
        $url = route('forum.moderation.discussions.destroy', ['discussion' => $this->discussion->id()->value]);

        $this->actingAs($this->moderator)->deleteJson($url, ['reason' => 'Spam'])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->assertInstanceOf(Discussion::class, app(DiscussionRepositoryInterface::class)->find($this->discussion->id()));

        $this->actingAs($this->author)->deleteJson($url, ['confirmed' => true])->assertForbidden();

        $this->actingAs($this->moderator)->deleteJson($url, ['confirmed' => true, 'reason' => 'Spam'])
            ->assertOk()
            ->assertJsonPath('url', '/foro/c/general');
        $this->assertNull(app(DiscussionRepositoryInterface::class)->find($this->discussion->id()));
    }

    public function test_hiding_a_post_shows_the_reason_to_its_author_and_not_to_others(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 18:30:00');

        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'hide', 'reason' => 'Fuera de tono'])
            ->assertOk()
            ->assertJsonPath('post.status', 'hidden')
            ->assertJsonPath('post.hiddenReason', 'Fuera de tono');

        $this->actingAs($this->anAccount())->get('/foro/t/1-sesion-del-viernes')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('posts.1.html', null)
                ->where('posts.1.hiddenReason', null)
                ->where('posts.1.placeholder', 'Mensaje oculto por la moderación'));
    }

    public function test_a_moderator_edits_someone_elses_post_and_the_edit_is_logged(): void
    {
        $this->actingAs($this->moderator)
            ->patchJson("/foro/mensajes/{$this->firstPost->id()->value}", ['document' => $this->text('Corregido por la moderación')])
            ->assertOk()
            ->assertJsonPath('post.html', '<p>Corregido por la moderación</p>');

        $this->assertSame('post_edited', ModerationLogModel::query()->sole()->action);

        // Anyone else is still forbidden
        $this->actingAs($this->anAccount())
            ->patchJson("/foro/mensajes/{$this->firstPost->id()->value}", ['document' => $this->text('Mío')])
            ->assertForbidden();
    }

    public function test_a_newcomers_reply_waits_where_the_category_asks_for_approval(): void
    {
        $this->askApproval(1);
        $newcomer = $this->anAccount();

        $this->actingAs($newcomer)->postJson($this->replyUrl(), ['document' => $this->text('Hola')])
            ->assertCreated()
            ->assertJsonPath('post.status', 'pending')
            ->assertJsonPath('post.number', null);

        // The author of the discussion has one post published: they post freely
        $this->actingAs($this->author)->postJson($this->replyUrl(), ['document' => $this->text('Bienvenido')])
            ->assertCreated()
            ->assertJsonPath('post.number', 2);

        // So do moderators
        $this->actingAs($this->moderator)->postJson($this->replyUrl(), ['document' => $this->text('Hola')])
            ->assertCreated()
            ->assertJsonPath('post.number', 3);

        $pending = app(PostRepositoryInterface::class)->pendingIn($this->discussion->id());
        $this->assertCount(1, $pending);

        $this->actingAs($this->moderator)->postJson($this->postUrl($pending[0]), ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('post.number', 4)
            ->assertJsonPath('post.status', 'visible');
    }

    public function test_a_newcomers_discussion_waits_hidden_from_everyone_but_them_and_moderation(): void
    {
        Event::fake([ForumDiscussionStarted::class]);
        config(['modules.settings.forum.announced_categories' => [$this->general->id()->value]]);
        $this->askApproval(1);
        $newcomer = $this->anAccount();

        $url = $this->actingAs($newcomer)->postJson('/foro/temas', [
            'title' => 'Me presento',
            'category' => $this->general->id()->value,
            'document' => $this->text('Hola a todos'),
        ])->assertCreated()->json('url');
        $this->assertIsString($url);
        Event::assertNotDispatched(ForumDiscussionStarted::class);

        $waiting = app(DiscussionRepositoryInterface::class)->findByNumber(2);
        $this->assertInstanceOf(Discussion::class, $waiting);
        $this->assertTrue($waiting->isAwaitingApproval());

        $this->actingAs($newcomer)->get($url)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('discussion.isAwaitingApproval', true)->where('reply.canPost', false));
        $this->actingAs($this->moderator)->get($url)->assertOk();
        $this->actingAs($this->author)->get($url)->assertNotFound();
        $this->get($url)->assertNotFound();

        [$first] = app(PostRepositoryInterface::class)->pendingIn($waiting->id());
        $this->actingAs($this->moderator)->postJson($this->postUrl($first), ['action' => 'approve'])->assertOk();

        $this->get($url)->assertOk();
        Event::assertDispatchedTimes(ForumDiscussionStarted::class, 1);
    }

    public function test_rejecting_a_post_takes_it_away(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 18:30:00', needsApproval: true);

        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'reject', 'reason' => 'Spam'])
            ->assertOk()
            ->assertJsonPath('removed', true);

        $this->assertNull(app(PostRepositoryInterface::class)->find($reply->id()));
        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'reject', 'reason' => 'Spam'])->assertNotFound();
    }

    public function test_starting_more_discussions_than_the_settings_allow_in_an_hour_answers_too_many_requests(): void
    {
        config(['modules.settings.forum.discussions_per_hour' => 1]);
        RateLimiter::clear('forum-discussions:'.strtolower($this->author->id));
        $start = fn (string $title): TestResponse => $this->actingAs($this->author)->postJson('/foro/temas', [
            'title' => $title,
            'category' => $this->general->id()->value,
            'document' => $this->text('Hola'),
        ]);

        $start('Primer tema')->assertCreated();
        $start('Segundo tema')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'última hora'));
    }

    public function test_emptying_a_post_takes_away_what_it_said_for_good(): void
    {
        $files = new RecordingFileReleaser;
        $this->app->instance(MediaFileReleaserInterface::class, $files);
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00', text: 'Mi teléfono');
        $id = $reply->id()->value;
        $image = 'forum/posts/2026/11/0b6f1d7e-3c1a-4f0e-9a51-6f1e2d3c4b5a.webp';
        DB::table('forum_post_revisions')->insert(['id' => (string) Str::uuid(), 'post_id' => $id, 'number' => 1, 'body' => json_encode(['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['origin' => 'upload', 'src' => $image, 'path' => null, 'alt' => null]]]]), 'plain_text' => 'Mi teléfono', 'created_at' => '2026-11-10 19:30:00']);
        DB::table('forum_reports')->insert(['id' => (string) Str::uuid(), 'post_id' => $id, 'reason' => 'personal_data', 'created_at' => '2026-11-10 20:00:00']);

        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])
            ->assertOk()
            ->assertJsonPath('post.status', 'deleted')
            ->assertJsonPath('post.html', null);

        $row = DB::table('forum_posts')->where('id', $id)->sole();
        $this->assertSame('', $row->plain_text);
        $this->assertNotNull($row->content_purged_at);
        $this->assertSame(2, (int) $row->number);
        $this->assertSame(0, DB::table('forum_post_revisions')->count());
        $this->assertSame([$image], $files->released);
        $this->assertSame('hidden', DB::table('forum_reports')->value('resolution'));
        $this->assertSame(1, (int) DB::table('forum_discussions')->value('post_count'));
        $entry = ModerationLogModel::query()->where('action', 'post_emptied')->sole();
        $this->assertStringNotContainsString('teléfono', (string) json_encode($entry->getAttributes(), JSON_UNESCAPED_UNICODE));

        // There is nothing left to empty
        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])->assertConflict();
    }

    public function test_emptying_a_post_takes_away_what_repeats_it(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00', text: 'Mi teléfono');
        $id = $reply->id()->value;
        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'hide', 'reason' => 'Da el teléfono 600'])->assertOk();
        DB::table('forum_reports')->insert([
            ['id' => (string) Str::uuid(), 'post_id' => $id, 'reason' => 'personal_data', 'note' => 'Es el 600', 'resolution' => 'hidden', 'created_at' => '2026-11-10 20:00:00'],
            ['id' => (string) Str::uuid(), 'post_id' => $id, 'reason' => 'personal_data', 'note' => 'El 600', 'resolution' => null, 'created_at' => '2026-11-10 21:00:00'],
        ]);
        $elsewhere = $this->aReply($this->discussion, '2026-11-10 19:10:00');
        $this->actingAs($this->moderator)->postJson($this->postUrl($elsewhere), ['action' => 'hide', 'reason' => 'Insulta'])->assertOk();

        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])->assertOk();

        $this->assertSame([], DB::table('forum_reports')->whereNotNull('note')->pluck('note')->all());
        // The reason given for emptying it stays: its author reads it (forum#222)
        $this->assertEqualsCanonicalizing(['Insulta', 'Spam'], ModerationLogModel::query()->whereNotNull('reason')->pluck('reason')->all());
        $this->assertSame(1, ModerationLogModel::query()->where('action', 'post_hidden')->where('post_id', $id)->count());
    }

    public function test_whoever_may_empty_a_post_is_told_every_post_that_may_repeat_it(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $id = $reply->id()->value;
        // One hidden by moderation, one in a discussion this moderator does not read, and one that points at it twice
        $hidden = $this->aReply($this->discussion, '2026-11-10 19:10:00');
        $twice = $this->aReply($this->discussion, '2026-11-10 19:20:00');
        [$away, $elsewhere] = $this->aDiscussion($this->aCategoryFor(CategoryAudience::signedIn(), 'aparte'));
        DB::table('forum_posts')->whereIn('id', [$hidden->id()->value, $id])->update(['status' => 'hidden']);
        DB::table('forum_discussions')->where('id', $away->id()->value)->update(['awaiting_approval' => true]);
        foreach ([[$hidden, 'quote'], [$twice, 'quote'], [$twice, 'reference'], [$elsewhere, 'quote']] as [$source, $kind]) {
            DB::table('forum_post_references')->insert(['source_post_id' => $source->id()->value, 'target_post_id' => $id, 'kind' => $kind]);
        }

        foreach ([[$this->moderator, 3], [UserModel::factory()->create(), null]] as [$reader, $copies]) {
            $this->actingAs($reader)->followingRedirects()->get("/foro/t/{$this->discussion->number()}")
                ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->where('posts.1.id', $id)->where('posts.1.copyCount', $copies));
        }
    }

    public function test_emptying_the_first_post_leaves_the_discussion_open(): void
    {
        $this->aReply($this->discussion, '2026-11-10 19:00:00');

        $this->actingAs($this->moderator)->postJson($this->postUrl($this->firstPost), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])->assertOk();

        $row = DB::table('forum_discussions')->sole();
        $this->assertSame([1, 0], [(int) $row->post_count, (int) $row->is_hidden]);
        $this->actingAs(UserModel::factory()->create())->followingRedirects()->get("/foro/t/{$this->discussion->number()}")
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->has('posts', 2)->where('posts.0.html', null)->where('posts.0.status', 'deleted'));
        $this->aReply($this->discussion, '2026-11-10 20:00:00');
        $this->assertSame(3, (int) DB::table('forum_posts')->max('number'));
    }

    public function test_renaming_the_discussion_of_an_erased_account_says_which_title_was_open(): void
    {
        $author = UserModel::factory()->create(['anonymized_at' => now()]);
        DB::table('forum_discussions')->update(['author_id' => $author->id, 'title' => 'Mesa de [dato retirado]']);
        $url = "/foro/temas/{$this->discussion->id()->value}/moderacion";

        $this->actingAs($this->moderator)->postJson($url, ['action' => 'rename', 'title' => 'Mesa de Ana', 'from' => 'Mesa de Ana Pérez'])
            ->assertConflict()
            ->assertJsonPath('reason', 'title_changed');
        $this->actingAs($this->moderator)->postJson($url, ['action' => 'rename', 'title' => 'Mesa del viernes', 'from' => 'Mesa de [dato retirado]'])->assertOk();
    }

    public function test_emptying_a_post_needs_the_box_ticked_and_the_whole_forum(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00');

        foreach ([[], ['confirmed' => false]] as $answer) {
            $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'empty', 'reason' => 'Spam', ...$answer])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('confirmed');
        }

        // Whoever moderates only this category hides, and never empties
        $role = RoleModel::query()->create(['name' => 'cronistas', 'display_name' => 'Cronistas']);
        $partial = $this->anAccount();
        $partial->roles()->attach($role->id);
        DB::table('forum_categories')->where('id', $this->general->id()->value)->update(['moderators' => json_encode(['role_ids' => [$role->id], 'roster' => null])]);
        $this->actingAs($partial)->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])->assertForbidden();

        $this->assertSame('Respuesta', DB::table('forum_posts')->where('id', $reply->id()->value)->value('plain_text'));
    }

    public function test_nobody_empties_a_post_while_impersonating(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        // The mode that lets everything run and saves nothing: what goes is let go outside the database
        app(ImpersonationServiceInterface::class)->start($admin, $this->moderator, ImpersonationMode::Simulate);

        $this->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])
            ->assertForbidden()
            ->assertJsonPath('reason', 'impersonating');

        $this->assertSame('Respuesta', DB::table('forum_posts')->where('id', $reply->id()->value)->value('plain_text'));
    }

    public function test_emptying_a_post_leaves_a_line_with_ids_alone(): void
    {
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $log = Log::spy();

        $this->actingAs($this->moderator)->postJson($this->postUrl($reply), ['action' => 'empty', 'confirmed' => true, 'reason' => 'Spam'])->assertOk();

        $log->shouldHaveReceived('info')->once()->with('[Forum] Post emptied for good.', ['actor_id' => $this->moderator->id, 'post_id' => $reply->id()->value]);
    }

    public function test_the_page_offers_to_empty_posts_only_to_whoever_moderates_the_whole_forum(): void
    {
        $url = '/foro/t/1-sesion-del-viernes';

        $this->actingAs($this->moderator)->get($url)->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
            ->where('moderation.canEmptyPosts', true));
        $this->actingAs($this->author)->get($url)->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->where('moderation', null));
    }

    public function test_an_edit_opened_before_its_author_was_erased_is_refused(): void
    {
        DB::table('users')->where('id', $this->author->id)->update(['anonymized_at' => now()]);
        $url = route('forum.posts.update', ['post' => $this->firstPost->id()->value]);

        $this->actingAs($this->moderator)->patchJson($url, ['document' => $this->text('Otra cosa'), 'version' => 'old'])
            ->assertConflict()
            ->assertJsonPath('reason', 'post_changed')
            ->assertJsonPath('message', 'El mensaje ha cambiado desde que lo abriste. Recarga la página y vuelve a editarlo.');
        $this->actingAs($this->moderator)->patchJson($url, ['document' => $this->text('Otra cosa'), 'version' => $this->firstPost->body()->fingerprint()])->assertOk();
    }

    public function test_the_moderation_endpoints_have_a_limit_per_person(): void
    {
        $routes = app('router')->getRoutes();

        foreach (['forum.moderation.discussions', 'forum.moderation.discussions.destroy', 'forum.moderation.posts'] as $name) {
            $middleware = $routes->getByName($name)?->gatherMiddleware() ?? [];
            $this->assertNotEmpty(array_filter($middleware, static fn (mixed $entry): bool => is_string($entry) && str_starts_with($entry, 'throttle:') && str_ends_with($entry, 'forum-moderation')), $name);
        }
    }

    private function askApproval(int $posts): void
    {
        $this->general->requireApprovalFor($posts);
        app(CategoryRepositoryInterface::class)->save($this->general);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return TestResponse<Response>
     */
    private function act(string $action, array $fields = [], ?UserModel $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->moderator)->postJson($this->actionsUrl(), ['action' => $action, ...$fields]);
    }

    private function peopleUrl(): string
    {
        return route('forum.moderation.discussions.people', ['discussion' => $this->discussion->id()->value]);
    }

    private function actionsUrl(): string
    {
        return route('forum.moderation.discussions', ['discussion' => $this->discussion->id()->value]);
    }

    private function postUrl(Post $post): string
    {
        return route('forum.moderation.posts', ['post' => $post->id()->value]);
    }

    private function replyUrl(): string
    {
        return route('forum.posts.store', ['discussion' => $this->discussion->id()->value]);
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }
}
