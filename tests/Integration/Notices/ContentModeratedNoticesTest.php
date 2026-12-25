<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Notices;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationItemDTO;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\ReportService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\ForumAccessMode;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\Enums\ReportResolution;
use Modules\Forum\Domain\Events\ForumContentModerated;
use Modules\Forum\Domain\Exceptions\ModerationRefusedException;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryModerators;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Listeners\NotifyAuthorsOfModeration;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Notifications\ContentModeratedNotification;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * Whoever wrote something moderation hides, deletes or rejects is told, with the reason (forum#222),
 * delivered for real through the queue (sync in tests).
 */
final class ContentModeratedNoticesTest extends ModuleTestCase
{
    use BuildsForumContent;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $category;

    private UserModel $author;

    private UserModel $starter;

    private UserModel $moderator;

    private Discussion $discussion;

    private Post $reply;

    /** @var list<array{string, MailMessage}> recipient id and mail */
    private array $mailed = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->author = $this->anAccount();
        $this->starter = $this->anAccount();
        $this->moderator = $this->anAccount('forum:forum.moderate');
        [$this->discussion] = $this->aDiscussion($this->category, authorId: strtolower($this->starter->id), title: 'La tumba');
        $this->reply = $this->replyBy($this->author, 'Palabras que nadie repite');

        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail' && $event->notification instanceof ContentModeratedNotification) {
                $this->mailed[] = [strtolower((string) $event->notifiable->getKey()), $event->notification->toMail($event->notifiable)];
            }
        });
    }

    public function test_hiding_a_post_tells_its_author_what_why_and_how_to_ask_for_a_review(): void
    {
        app(SettingsServiceInterface::class)->set('legal_entity_email', 'hola@example.test');

        $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Falta al respeto a otras personas.');

        $notice = $this->latest($this->author);
        $this->assertSame('La moderación ha ocultado tu mensaje en "La tumba"', $notice->title);
        $this->assertSame('Motivo: Falta al respeto a otras personas. Si no estás de acuerdo, puedes pedir que se revise escribiendo a hola@example.test.', $notice->body);
        $this->assertStringEndsWith('/2', (string) preg_replace('/[#?].*$/', '', $notice->url));

        $mail = $this->mailTo($this->author);
        $text = $this->textOf($mail);
        $this->assertSame('La moderación ha ocultado tu mensaje en "La tumba"', $mail->subject);
        $this->assertStringContainsString('Falta al respeto a otras personas.', $text);
        $this->assertStringContainsString('hola@example.test', $text);

        // Never who, nor what the post said, and nobody else hears of it
        foreach ([$notice->title.$notice->body, $text] as $said) {
            $this->assertStringNotContainsString((string) $this->moderator->name, $said);
            $this->assertStringNotContainsString('Palabras', $said);
        }
        $this->assertNothingFor($this->starter);
        $this->assertNothingFor($this->moderator);
    }

    public function test_without_an_address_the_notice_still_says_a_review_may_be_asked_for(): void
    {
        $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Spam');

        $this->assertStringEndsWith('puedes pedir a la asociación que se revise.', (string) $this->latest($this->author)->body);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function decisions(): array
    {
        return [
            'reject a reply' => ['reject', 'La moderación ha rechazado tu mensaje en "La tumba"'],
            'reject a new discussion' => ['reject the discussion', 'La moderación ha rechazado tu tema "Mi campaña"'],
            'empty a post' => ['empty', 'La moderación ha borrado tu mensaje en "La tumba"'],
            'hide a reported post' => ['resolve', 'La moderación ha ocultado tu mensaje en "La tumba"'],
        ];
    }

    #[DataProvider('decisions')]
    public function test_every_way_of_taking_a_post_away_tells_its_author_once(string $decision, string $title): void
    {
        match ($decision) {
            'reject' => $this->moderation()->reject($this->moderator, $this->replyBy($this->author, 'Pendiente', pending: true)->id(), 'Repetido'),
            'reject the discussion' => $this->moderation()->reject($this->moderator, $this->aDiscussion($this->category, authorId: strtolower($this->author->id), needsApproval: true, title: 'Mi campaña')[1]->id(), 'Repetido'),
            'empty' => $this->moderation()->emptyPost($this->moderator, $this->reply->id(), 'Repetido'),
            default => $this->resolveReport(),
        };

        $this->assertSame(1, app(SiteNotificationServiceInterface::class)->total($this->author));
        $this->assertCount(1, $this->mailsTo($this->author));
        $this->assertSame($title, $this->latest($this->author)->title);
        $this->assertStringStartsWith('Motivo: Repetido', (string) $this->latest($this->author)->body);
        $this->assertStringContainsString('Motivo: Repetido', $this->textOf($this->mailTo($this->author)));
    }

    public function test_a_whole_discussion_tells_everybody_who_wrote_in_it_once_each(): void
    {
        $this->replyBy($this->author, 'Otra');
        $this->replyBy($this->moderator, 'La mía');
        $away = $this->anAccount();
        $hidden = $this->replyBy($away, 'Ya oculto');
        DB::table('forum_posts')->where('id', $hidden->id()->value)->update(['status' => 'hidden']);

        $this->moderation()->delete($this->moderator, $this->discussion->id(), 'Es publicidad');

        $this->assertSame('La moderación ha borrado tu tema "La tumba"', $this->latest($this->starter)->title);
        $this->assertSame('La moderación ha borrado el tema "La tumba", en el que habías escrito', $this->latest($this->author)->title);
        $this->assertSame('/foro', $this->latest($this->author)->url);
        foreach ([$this->starter, $this->author] as $told) {
            $this->assertSame(1, app(SiteNotificationServiceInterface::class)->total($told));
            $this->assertCount(1, $this->mailsTo($told));
        }
        $this->assertNothingFor($this->moderator);
        $this->assertNothingFor($away);
    }

    public function test_hiding_a_discussion_and_showing_it_again_tells_both(): void
    {
        $this->moderation()->hide($this->moderator, $this->discussion->id(), 'Lo estamos revisando');
        $this->assertSame('La moderación ha ocultado el tema "La tumba", en el que habías escrito', $this->latest($this->author)->title);
        // They cannot read it: the notice leads to the forum
        $this->assertSame('/foro', $this->latest($this->starter)->url);

        $this->moderation()->show($this->moderator, $this->discussion->id());

        $this->assertSame('Vuelve a verse tu tema "La tumba", que la moderación había ocultado', $this->latest($this->starter)->title);
        $this->assertNull($this->latest($this->starter)->body);
        $this->assertSame('Vuelve a verse el tema "La tumba", en el que habías escrito', $this->latest($this->author)->title);
        $this->assertStringStartsWith('/foro/t/', $this->latest($this->author)->url);
        $this->assertStringNotContainsString('revisando', $this->textOf($this->mailTo($this->author)));
    }

    public function test_what_was_undone_before_its_notice_arrives_says_nothing_and_a_newer_decision_speaks_for_itself(): void
    {
        $events = $this->withheld(function (): void {
            $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'El primer motivo');
            $this->moderation()->showPost($this->moderator, $this->reply->id());
            $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'El segundo motivo');
        });

        $this->assertCount(3, $events);
        $this->deliver($events[0]);
        $this->deliver($events[1]);
        $this->assertNothingFor($this->author);

        $this->deliver($events[2]);
        $this->assertStringContainsString('El segundo motivo', (string) $this->latest($this->author)->body);
    }

    public function test_a_reason_written_for_the_log_alone_is_never_told(): void
    {
        $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Lo denunció Luis');
        DB::table('site_notifications')->delete();
        $this->mailed = [];
        // As a version before this one left it
        $entry = ModerationLogModel::query()->where('action', 'post_hidden')->sole();
        $entry->update(['details' => array_diff_key($entry->details ?? [], [ModerationLogEntry::FOR_AUTHOR => true])]);

        $this->deliver(new ForumContentModerated($entry->id, [strtolower($this->author->id)]));
        $this->moderation()->showPost($this->moderator, $this->reply->id());

        $this->assertNothingFor($this->author);
    }

    public function test_only_ids_wait_in_the_queue(): void
    {
        $events = $this->withheld(fn () => $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Falta al respeto'));

        foreach ([$events[0], new ContentModeratedNotification($events[0]->entryId)] as $queued) {
            $this->assertStringNotContainsString('Falta', serialize($queued));
            $this->assertStringNotContainsString('tumba', serialize($queued));
        }
    }

    public function test_whoever_moderates_their_own_post_hears_nothing_not_even_when_somebody_shows_it_again(): void
    {
        $own = $this->replyBy($this->moderator, 'Me equivoqué');

        $this->moderation()->hidePost($this->moderator, $own->id(), 'Me equivoqué de tema');
        $this->moderation()->showPost($this->anAccount('forum:forum.moderate'), $own->id());

        $this->assertNothingFor($this->moderator);
    }

    public function test_accounts_that_cannot_be_reached_and_bots_hear_nothing(): void
    {
        $system = UserModel::query()->withBots()->findOrFail(app(SystemAccountInterface::class)->id());
        $automatic = $this->replyBy($system, 'Automático');
        $anonymized = $this->replyBy($gone = $this->anAccount(), 'Adiós');
        $gone->forceFill(['anonymized_at' => CarbonImmutable::now()])->save();
        $this->author->delete();

        foreach ([$automatic, $anonymized, $this->reply] as $post) {
            $this->moderation()->hidePost($this->moderator, $post->id(), 'Spam');
        }

        $this->assertSame([], $this->mailed);
        $this->assertSame(0, DB::table('site_notifications')->count());
    }

    public function test_a_forum_in_preview_tells_nothing_to_whoever_does_not_see_it(): void
    {
        config(['modules.settings.forum.access' => ForumAccessMode::Preview->value]);

        $this->moderation()->hidePost($this->anAccount('forum:forum.moderate', 'forum:forum.preview'), $this->reply->id(), 'Spam');

        $this->assertNothingFor($this->author);
    }

    public function test_nothing_is_announced_while_impersonating(): void
    {
        $context = $this->createStub(ImpersonationContextInterface::class);
        $context->method('isActive')->willReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->assertSame([], $this->withheld(fn () => $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Spam')));
    }

    public function test_somebody_who_left_a_private_category_is_told_without_its_title(): void
    {
        $role = strtolower((string) $this->anAccount('forum:nothing.view')->roles()->firstOrFail()->id);
        $this->category->changeAccess(CategoryAudience::roles([$role]), CategoryAudience::roles([$role]), CategoryModerators::none());
        app(CategoryRepositoryInterface::class)->save($this->category);
        app()->forgetScopedInstances();

        $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Spam');

        $this->assertSame('La moderación ha ocultado un mensaje tuyo del foro', $this->latest($this->author)->title);
        $this->assertSame('/foro', $this->latest($this->author)->url);
        $this->assertStringNotContainsString('tumba', $this->textOf($this->mailTo($this->author)));
    }

    public function test_the_bell_cuts_a_long_reason_never_how_to_ask_for_a_review_and_the_mail_has_it_whole(): void
    {
        $reason = str_repeat('Repite lo mismo. ', 28).'Fin';

        $this->moderation()->delete($this->moderator, $this->discussion->id(), $reason);

        $body = (string) $this->latest($this->author)->body;
        $this->assertStringContainsString('… Si no estás de acuerdo', $body);
        $this->assertStringEndsWith('que se revise.', $body);
        $this->assertStringContainsString($reason, $this->textOf($this->mailTo($this->author)));
    }

    public function test_the_mail_shows_the_reason_and_the_title_as_text(): void
    {
        $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Mira [aquí](https://malo.test) *ya*');

        $html = (string) $this->mailTo($this->author)->render();
        $this->assertStringNotContainsString('href="https://malo.test"', $html);
        $this->assertStringContainsString('[aquí](https://malo.test) *ya*', html_entity_decode($html));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function withoutReason(): array
    {
        return ['nothing' => [''], 'blanks' => ["  \n\t"], 'invisible characters' => ["\u{200B}\u{00A0}\u{FEFF}"]];
    }

    #[DataProvider('withoutReason')]
    public function test_nothing_is_taken_away_without_a_reason(string $reason): void
    {
        $pending = $this->replyBy($this->author, 'Pendiente', pending: true);
        $refused = 0;

        foreach ([
            fn () => $this->moderation()->hide($this->moderator, $this->discussion->id(), $reason),
            fn () => $this->moderation()->delete($this->moderator, $this->discussion->id(), $reason),
            fn () => $this->moderation()->hidePost($this->moderator, $this->reply->id(), $reason),
            fn () => $this->moderation()->reject($this->moderator, $pending->id(), $reason),
            fn () => $this->moderation()->emptyPost($this->moderator, $this->reply->id(), $reason),
            fn () => app(ReportService::class)->resolve($this->moderator, $this->reply->id(), ReportResolution::Hidden, $reason),
        ] as $action) {
            try {
                $action();
            } catch (ModerationRefusedException $refusal) {
                $this->assertSame(ModerationRefusedException::REASON_REQUIRED, $refusal->reason);
                $refused++;
            }
        }

        $this->assertSame(6, $refused);
        $this->assertSame(0, ModerationLogModel::query()->count());
        $this->assertNothingFor($this->author);
    }

    public function test_emptying_a_post_takes_away_the_earlier_notices_about_it(): void
    {
        $other = $this->replyBy($this->author, 'Otro');
        $this->moderation()->hidePost($this->moderator, $this->reply->id(), 'Da el teléfono 600');
        $this->moderation()->hidePost($this->moderator, $other->id(), 'Está repetido');

        $this->moderation()->emptyPost($this->moderator, $this->reply->id(), 'Contiene datos personales');

        $bodies = implode(' | ', array_map(static fn (SiteNotificationItemDTO $item): string => (string) $item->body, app(SiteNotificationServiceInterface::class)->latest($this->author, 10)));
        $this->assertStringNotContainsString('600', $bodies);
        $this->assertStringContainsString('Está repetido', $bodies);
        $this->assertStringContainsString('Contiene datos personales', $bodies);
    }

    public function test_erasing_whoever_started_the_discussion_takes_away_what_others_were_told_about_it(): void
    {
        $this->moderation()->hide($this->moderator, $this->discussion->id(), 'Quien lo abrió insulta');
        $this->assertSame(1, app(SiteNotificationServiceInterface::class)->total($this->author));

        $result = app(PersonalDataReaderInterface::class)->eraseFor(PersonalDataSubject::forAccount(strtolower($this->starter->id)));

        $this->assertSame([], $result->failedSources);
        $this->assertSame(0, app(SiteNotificationServiceInterface::class)->total($this->author));
        $this->assertNull(ModerationLogModel::query()->where('action', 'discussion_hidden')->sole()->reason);
    }

    public function test_the_notices_use_the_mandatory_category(): void
    {
        $category = app(MailCategoryRegistryInterface::class)->forNotification(new ContentModeratedNotification('00000000-0000-4000-8000-000000000000'));

        $this->assertNotNull($category);
        $this->assertSame(ForumMailCategories::SUSPENSIONS, $category->key);
        $this->assertTrue($category->isMandatory() && $category->site && ! $category->digestible);
    }

    private function resolveReport(): void
    {
        $service = app(ReportService::class);
        $service->report($this->starter, $this->reply->id(), ReportReason::Spam, 'Lo dice Ana');
        $service->resolve($this->moderator, $this->reply->id(), ReportResolution::Hidden, 'Repetido');
    }

    /**
     * What moderation announced, kept from its listeners: the queue is slow.
     *
     * @return list<ForumContentModerated>
     */
    private function withheld(callable $do): array
    {
        $events = [];
        Event::fake([ForumContentModerated::class]);
        $do();
        foreach (Event::dispatched(ForumContentModerated::class) as [$event]) {
            $events[] = $event;
        }

        return $events;
    }

    private function deliver(ForumContentModerated $event): void
    {
        (new NotifyAuthorsOfModeration)->handle($event);
    }

    private function replyBy(UserModel $user, string $text, bool $pending = false): Post
    {
        return app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower($user->id), self::aBody($text), CarbonImmutable::now(), needsApproval: $pending);
    }

    /**
     * @return list<MailMessage>
     */
    private function mailsTo(UserModel $user): array
    {
        return array_column(array_filter($this->mailed, static fn (array $mail): bool => $mail[0] === strtolower($user->id)), 1);
    }

    private function mailTo(UserModel $user): MailMessage
    {
        $mails = $this->mailsTo($user);
        $this->assertNotSame([], $mails);

        return array_last($mails);
    }

    private function textOf(MailMessage $mail): string
    {
        // As text, a line is its Markdown: what people wrote comes escaped
        return $mail->subject.' '.stripslashes(implode(' ', array_map(strval(...), $mail->introLines)));
    }

    private function assertNothingFor(UserModel $user): void
    {
        $this->assertSame([], $this->mailsTo($user));
        $this->assertSame(0, app(SiteNotificationServiceInterface::class)->total($user));
    }

    private function latest(UserModel $user): SiteNotificationItemDTO
    {
        $items = app(SiteNotificationServiceInterface::class)->latest($user, 1);
        $this->assertNotSame([], $items);

        return $items[0];
    }

    private function moderation(): ForumModeration
    {
        return app(ForumModeration::class);
    }
}
