<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Privacy;

use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\PostLikeService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\FollowLevel;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\ForumServiceProvider;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * The account name (`users.name`), usually the person's own full name, never leaves the team (forum#227).
 * Everybody who writes here did so before the forum asked for a public name and still has none, and the
 * whole of each answer is read, not only what the page draws.
 */
final class AccountNameNeverShownTest extends ModuleTestCase
{
    use BuildsForumContent;
    use UsesUtcStorage;

    private const string UNNAMED = 'Participante sin nombre público';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private UserModel $starter;

    private UserModel $replier;

    private UserModel $reader;

    private Category $category;

    private Discussion $discussion;

    private Post $opening;

    private Post $answer;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->useUtcStorage();
        $this->starter = UserModel::factory()->create(['name' => 'Unareal Secretísima', 'display_name' => null]);
        $this->replier = UserModel::factory()->create(['name' => 'Dosreal Secretísima', 'display_name' => " \u{A0}"]);
        $this->reader = UserModel::factory()->create(['name' => 'Ana Cuenta', 'display_name' => 'Ana']);

        $this->category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        [$this->discussion, $this->opening] = $this->aDiscussion($this->category, authorId: strtolower($this->starter->id), title: 'La tumba');
        $this->follow($this->reader);
        $this->answer = $this->write($this->replier, [
            ['type' => 'postQuote', 'attrs' => ['postId' => $this->opening->id()->value], 'content' => [$this->paragraph('Primer mensaje')]],
            $this->paragraph('Totalmente de acuerdo', $this->starter),
        ], 'Primer mensaje Totalmente de acuerdo @'.self::UNNAMED);
        app(PostLikeService::class)->like($this->starter, $this->answer->id());
    }

    public function test_the_discussion_says_that_nobody_has_a_public_name(): void
    {
        $page = $this->get("/foro/t/{$this->discussion->number()}-la-tumba")->assertOk()->viewData('page');
        $posts = $page['props']['posts'];

        $this->assertSame([self::UNNAMED, self::UNNAMED], array_column($posts, 'authorName'));
        // The mention and whoever is quoted
        $this->assertSame(2, substr_count((string) $posts[1]['html'], self::UNNAMED));
        $this->assertStringContainsString(self::UNNAMED, (string) json_encode($posts[1]['likes'], JSON_UNESCAPED_UNICODE));
    }

    public function test_no_page_nor_answer_carries_an_account_name(): void
    {
        $discussion = "/foro/t/{$this->discussion->number()}-la-tumba";
        $answer = "/foro/mensajes/{$this->answer->id()->value}";
        $moderator = $this->anAccount('forum:forum.moderate');
        $urls = [
            '/foro', '/foro/c/general', $discussion, "{$discussion}?autor=".strtolower($this->replier->id), '/foro/buscar?q=acuerdo', '/buscar?q=acuerdo',
            "/foro/mensajes/{$this->opening->id()->value}/respuestas", "{$answer}/vista", "{$answer}/autor",
            "/foro/temas/{$this->discussion->id()->value}/novedades?despues=0",
        ];

        foreach ([null, $this->reader, $moderator] as $viewer) {
            foreach ($urls as $url) {
                $response = $viewer instanceof UserModel ? $this->actingAs($viewer)->get($url) : $this->get($url);
                $response->assertOk();
                $this->assertNamesNobody((string) $response->getContent(), $url);
            }
        }

        foreach (["/foro/temas/{$this->discussion->id()->value}/menciones?q=real", "/foro/novedades?temas={$this->discussion->id()->value}", '/perfil'] as $url) {
            $response = $this->actingAs($this->reader)->get($url);
            $response->assertOk();
            $this->assertNamesNobody((string) $response->getContent(), $url);
        }
    }

    public function test_the_moderation_pages_and_the_versions_name_nobody(): void
    {
        app(ForumWriter::class)->editPost($this->opening->id(), self::aBody('Primer mensaje corregido'), strtolower($this->starter->id), CarbonImmutable::now());
        $this->actingAs($this->reader)->postJson("/foro/mensajes/{$this->answer->id()->value}/denuncias", ['reason' => 'spam'])->assertSuccessful();
        app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower($this->replier->id), self::aBody('Sin aprobar'), CarbonImmutable::now(), needsApproval: true);
        $moderator = $this->anAccount('forum:forum.moderate');

        $queue = $this->actingAs($moderator)->get('/foro/moderacion');
        $queue->assertOk();
        $this->assertSame(self::UNNAMED, $queue->viewData('page')['props']['reported'][0]['authorName']);
        $this->assertSame(self::UNNAMED, $queue->viewData('page')['props']['pending'][0]['authorName']);
        $this->assertNamesNobody((string) $queue->getContent());

        $versions = $this->actingAs($moderator)->getJson("/foro/mensajes/{$this->opening->id()->value}/versiones");
        $versions->assertOk();
        $this->assertStringContainsString(self::UNNAMED, (string) json_encode($versions->json(), JSON_UNESCAPED_UNICODE));
        $this->assertNamesNobody((string) $versions->getContent());
    }

    public function test_the_notices_the_mails_and_the_digest_name_nobody(): void
    {
        $digested = UserModel::factory()->create(['name' => 'Eva Cuenta', 'display_name' => 'Eva']);
        app(MailPreferenceServiceInterface::class)->update($digested, [ForumMailCategories::REPLIES => MailDelivery::Digest]);
        $this->follow($digested);

        $this->write($this->replier, [$this->paragraph('Díselo a', $this->reader, $this->starter)], 'Díselo a @Ana @'.self::UNNAMED);
        $mine = $this->write($this->reader, [$this->paragraph('Yo también')], 'Yo también');
        app(PostLikeService::class)->like($this->replier, $mine->id());

        $stored = DB::table('site_notifications')->get()->toJson(JSON_UNESCAPED_UNICODE);
        $this->assertGreaterThan(1, app(SiteNotificationServiceInterface::class)->total($this->reader));
        $this->assertStringContainsString(self::UNNAMED, $stored);
        $this->assertNamesNobody($stored);

        $lines = DB::table('user_mail_digest_items')->where('user_id', $digested->id)->get()->toJson(JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString(self::UNNAMED, $lines);
        $this->assertNamesNobody($lines);

        $mails = $this->mails();
        $this->assertStringContainsString(self::UNNAMED, $mails);
        $this->assertNamesNobody($mails);
    }

    public function test_nothing_handed_to_the_search_or_the_core_carries_an_account_name(): void
    {
        $provider = $this->app->getProvider(ForumServiceProvider::class);
        $this->assertInstanceOf(ForumServiceProvider::class, $provider);
        $read = [];

        foreach ($provider->registerSearchSources() as $source) {
            $read[] = iterator_to_array($this->app->make($source)->documents(), false);
        }

        foreach ($provider->registerActivitySources() as $source) {
            foreach ([$this->discussion->id()->value, $this->answer->id()->value] as $id) {
                $read[] = $this->app->make($source)->facts($id);
                $read[] = $this->app->make($source)->describe([$id], $this->reader);
            }
        }

        $this->assertGreaterThan(2, count(array_filter($read)));
        $this->assertNamesNobody(print_r($read, true).DB::table('search_documents')->get()->toJson(JSON_UNESCAPED_UNICODE));
    }

    /**
     * A post keeps its words as plain text too, for the search and the excerpts. One written before the
     * forum asked for a public name may keep there the account name of whoever it mentions: writing that
     * text again, with nothing else changed, takes it out of there and of the search.
     */
    public function test_the_text_kept_of_an_old_mention_can_be_written_again_without_the_name(): void
    {
        $id = $this->answer->id();
        PostModel::query()->findOrFail($id->value)->update(['plain_text' => 'Totalmente de acuerdo @Unareal Secretísima']);
        $this->assertStringContainsString('Unareal', DB::table('search_documents')->get()->toJson(JSON_UNESCAPED_UNICODE));

        app(ForumWriter::class)->changePlainText($id, static function (): void {});

        $post = PostModel::query()->findOrFail($id->value);
        $this->assertStringContainsString('@'.self::UNNAMED, $post->plain_text);
        $this->assertNamesNobody($post->plain_text.DB::table('search_documents')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $this->assertNull($post->edited_at);
    }

    /**
     * What is quoted is copied as text into the quotation, so it never comes from the text kept of an old
     * post: neither what the page hands to quote, nor its description, nor what a quotation is checked against.
     */
    public function test_an_old_text_with_the_name_is_neither_handed_to_quote_nor_accepted_in_a_quotation(): void
    {
        $opening = $this->write($this->replier, [$this->paragraph('Lo dijo', $this->starter), $this->paragraph('ayer')], 'texto');
        foreach ([$opening, $this->answer] as $post) {
            PostModel::query()->findOrFail($post->id()->value)->update(['plain_text' => "Lo dijo @Unareal Secretísima\nayer"]);
        }

        $page = $this->actingAs($this->reader)->get("/foro/t/{$this->discussion->number()}-la-tumba")->assertOk();
        $posts = array_column($page->viewData('page')['props']['posts'], null, 'id');
        $given = $posts[$opening->id()->value]['quoteText'];
        $this->assertStringContainsString('Lo dijo @'.self::UNNAMED, (string) preg_replace('/\s+/u', ' ', $given));
        $this->assertNamesNobody((string) $page->getContent());

        $this->quote($opening, 'Lo dijo @Unareal Secretísima')->assertUnprocessable();
        $this->quote($opening, $given)->assertCreated();
        $this->assertNamesNobody((string) PostModel::query()->latest('number')->firstOrFail()->toJson(JSON_UNESCAPED_UNICODE));
    }

    /**
     * Whoever chooses a public name, or another one, is quoted by the one of now.
     */
    public function test_a_mention_is_quoted_by_the_name_of_now(): void
    {
        $post = $this->write($this->replier, [$this->paragraph('Lo dijo', $this->reader)], 'Lo dijo @Ana');
        $this->reader->update(['display_name' => 'Anabel']);

        $this->quote($post, 'Lo dijo @Anabel')->assertCreated();
    }

    public function test_the_description_of_the_page_names_nobody(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->category, authorId: strtolower($this->starter->id), title: 'Otra');
        PostModel::query()->findOrFail($opening->id()->value)->update([
            'body' => ['type' => 'doc', 'content' => [$this->paragraph('Empieza', $this->starter)]],
            'plain_text' => 'Empieza @Unareal Secretísima',
        ]);

        $page = $this->get("/foro/t/{$discussion->number()}-otra")->assertOk();

        $this->assertStringContainsString('@'.self::UNNAMED, (string) json_encode($page->viewData('page')['props']['seo'], JSON_UNESCAPED_UNICODE));
        $this->assertNamesNobody((string) $page->getContent());
    }

    /**
     * @return TestResponse<Response>
     */
    private function quote(Post $post, string $text): TestResponse
    {
        return $this->actingAs($this->reader)->postJson("/foro/temas/{$this->discussion->id()->value}/mensajes", ['document' => ['type' => 'doc', 'content' => [
            ['type' => 'postQuote', 'attrs' => ['postId' => $post->id()->value], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]],
            $this->paragraph('Eso'),
        ]]]);
    }

    private function follow(UserModel $user): void
    {
        app(FollowsInterface::class)->setDiscussionLevel(strtolower($user->id), $this->discussion->id(), FollowLevel::Following, CarbonImmutable::now());
    }

    /**
     * @param  list<array<string, mixed>>  $content
     */
    private function write(UserModel $author, array $content, string $text): Post
    {
        return app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower($author->id), new PostBody(['type' => 'doc', 'content' => $content], $text), CarbonImmutable::now(), needsApproval: false);
    }

    /**
     * @return array<string, mixed>
     */
    private function paragraph(string $text, UserModel ...$mentioned): array
    {
        return ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => $text.' '],
            ...array_map(static fn (UserModel $user): array => ['type' => 'mention', 'attrs' => ['id' => strtolower($user->id)]], array_values($mentioned)),
        ]];
    }

    /**
     * Subject and both parts of every mail to somebody other than the people without a public name.
     */
    private function mails(): string
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $text = '';

        /** @var SentMessage $message */
        foreach ($transport->messages()->all() as $message) {
            $email = $message->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);
            if ($email->getTo()[0]->getAddress() === $this->reader->email) {
                $text .= $email->getSubject().$email->getHtmlBody().$email->getTextBody();
            }
        }

        return $text;
    }

    private function assertNamesNobody(string $content, string $where = ''): void
    {
        foreach (['Unareal', 'Dosreal', 'Secretísima', 'Secret\u00edsima', 'Secret&iacute;sima'] as $piece) {
            $this->assertStringNotContainsString($piece, $content, $where);
        }
    }
}
