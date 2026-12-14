<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Http;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Messaging\Services\MessagingLinksInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\UserBlocksInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationEndReason;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Inertia\Testing\AssertableInertia;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\SuspensionService;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * «Escribir un mensaje privado» next to the author of a post (forum#88, rebuilt on the core in
 * forum#177): the core's link to start a private conversation with that person
 * (MessagingLinksInterface::startUrlsFor()), only where the core says the reader could. The core
 * decides alike for the site setting, a block, a hidden profile or an impersonation; the forum's
 * own suspension no longer has a say over private messages.
 */
final class PrivateMessageLinksTest extends ModuleTestCase
{
    use BuildsForumContent;
    use UsesUtcStorage;

    private const string URL = '/foro/t/1-sesion-del-viernes';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private UserModel $author;

    private UserModel $reader;

    private Discussion $discussion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->author = $this->anAccount();
        $this->reader = $this->anAccount();
        [$this->discussion] = $this->aDiscussion($category, authorId: strtolower($this->author->id));
    }

    public function test_a_reader_who_may_write_to_the_author_gets_the_cores_link(): void
    {
        $this->actingAs($this->reader)->get(self::URL)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Forum/Discussion', false)
                ->where('posts.0.messageUrl', $this->expectedUrl()));
        // The core's page, by profile address: never an account id
        $this->assertStringStartsWith('/mensajes/nueva?para=', $this->expectedUrl());
        $this->assertStringNotContainsString(strtolower($this->author->id), $this->expectedUrl());
    }

    public function test_no_link_while_the_site_takes_no_free_conversations(): void
    {
        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::Off);

        $this->assertNoLinkFor($this->reader);
    }

    public function test_guests_and_the_author_get_none(): void
    {
        $this->get(self::URL)->assertInertia(fn (AssertableInertia $page) => $page->where('posts.0.messageUrl', null));
        $this->actingAs($this->author)->get(self::URL)->assertInertia(fn (AssertableInertia $page) => $page->where('posts.0.messageUrl', null));
    }

    public function test_a_forum_suspension_no_longer_decides_about_private_messages(): void
    {
        app(SuspensionService::class)->suspend(UserModel::factory()->admin()->create(), $this->reader->id, 'Spam', null);

        app()->forgetScopedInstances();
        $this->actingAs($this->reader)->get(self::URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('posts.0.messageUrl', $this->expectedUrl()));
    }

    public function test_an_author_whose_profile_the_reader_may_not_see_gets_no_link(): void
    {
        UserProfileModel::query()->whereKey($this->author->id)->update(['visibility' => 'hidden']);

        $this->assertNoLinkFor($this->reader);
    }

    public function test_a_deactivated_or_anonymized_author_gets_no_link(): void
    {
        $this->author->delete();
        $this->assertNoLinkFor($this->reader);

        $this->author->restore();
        app(UserServiceInterface::class)->anonymize($this->author->id);
        $this->assertNoLinkFor($this->anAccount());
    }

    public function test_an_author_who_blocked_the_reader_gets_no_link_and_the_one_who_blocked_still_does(): void
    {
        app(UserBlocksInterface::class)->block(strtolower($this->author->id), strtolower($this->reader->id));

        $this->assertNoLinkFor($this->reader);
        // Blocking is one way: whoever blocked may still write to the person they blocked
        $reply = app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower($this->reader->id), self::aBody('Hola'), new DateTimeImmutable('2026-11-10 18:05:00'), false);
        app()->forgetScopedInstances();
        $this->actingAs($this->author)->get(self::URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('posts.1.id', $reply->id()->value)
                ->where('posts.1.messageUrl', $this->expectedUrl($this->author, $this->reader)));
    }

    public function test_no_link_while_impersonating(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $impersonation = app(ImpersonationServiceInterface::class);
        $impersonation->start($admin, $this->reader, ImpersonationMode::ReadOnly);

        $this->get(self::URL)->assertInertia(fn (AssertableInertia $page) => $page->where('posts.0.messageUrl', null));
        $impersonation->stop(ImpersonationEndReason::Stopped);
    }

    public function test_posts_without_a_person_shown_get_no_link(): void
    {
        $system = app(SystemAccountInterface::class)->id();
        app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), $system, self::aBody('Aviso'), new DateTimeImmutable('2026-11-10 18:05:00'), false);
        $this->aReply($this->discussion, '2026-11-10 18:06:00');

        $this->actingAs($this->reader)->get(self::URL)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('posts.1.messageUrl', null)
                ->where('posts.2.messageUrl', null));
    }

    public function test_one_question_to_the_core_per_page_whatever_the_number_of_posts(): void
    {
        $other = $this->anAccount();
        for ($minute = 5; $minute < 12; $minute++) {
            $writer = $minute % 2 === 0 ? $this->author : $other;
            app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower($writer->id), self::aBody('Otra'), new DateTimeImmutable(sprintf('2026-11-10 18:%02d:00', $minute)), false);
        }
        $links = new class(app(MessagingLinksInterface::class)) implements MessagingLinksInterface
        {
            /** @var list<list<string>> */
            public array $calls = [];

            public function __construct(private readonly MessagingLinksInterface $inner) {}

            public function startUrlsFor(Authenticatable $viewer, array $userIds): array
            {
                $this->calls[] = $userIds;

                return $this->inner->startUrlsFor($viewer, $userIds);
            }
        };
        $this->app->instance(MessagingLinksInterface::class, $links);

        $this->actingAs($this->reader)->get(self::URL)->assertOk();

        $this->assertCount(1, $links->calls);
        $this->assertEqualsCanonicalizing([strtolower($this->author->id), strtolower($other->id)], $links->calls[0]);
    }

    public function test_posts_arriving_while_the_page_is_open_carry_it_too(): void
    {
        app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower($this->author->id), self::aBody('Otra'), new DateTimeImmutable('2026-11-10 18:05:00'), false);

        $this->actingAs($this->reader)->getJson(route('forum.discussions.updates', ['discussion' => $this->discussion->id()->value, 'despues' => 1]))
            ->assertOk()
            ->assertJsonPath('posts.0.messageUrl', $this->expectedUrl());
    }

    private function assertNoLinkFor(UserModel $reader): void
    {
        app()->forgetScopedInstances();
        $this->actingAs($reader)->get(self::URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('posts.0.messageUrl', null));
    }

    /**
     * The core's own link, asked of the core itself, so the test follows whatever form it takes.
     */
    private function expectedUrl(?UserModel $viewer = null, ?UserModel $to = null): string
    {
        $viewer ??= $this->reader;
        $to ??= $this->author;
        $url = app(MessagingLinksInterface::class)->startUrlsFor($viewer, [strtolower($to->id)])[strtolower($to->id)] ?? null;
        $this->assertIsString($url);

        return $url;
    }
}
