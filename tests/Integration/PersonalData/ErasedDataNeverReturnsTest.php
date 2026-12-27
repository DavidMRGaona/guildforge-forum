<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\PersonalData;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Forum\Application\DTOs\CharacterInputDTO;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\CharacterService;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\MemberTitleService;
use Modules\Forum\Application\Services\SuspensionService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Entities\Suspension;
use Modules\Forum\Domain\Enums\ReportResolution;
use Modules\Forum\Domain\Exceptions\ForumActionDeniedException;
use Modules\Forum\Domain\Exceptions\InvalidCharacterException;
use Modules\Forum\Domain\Exceptions\InvalidDocumentException;
use Modules\Forum\Domain\Exceptions\ModerationRefusedException;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\Repositories\ReportRepositoryInterface;
use Modules\Forum\Domain\Repositories\SuspensionRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Domain\ValueObjects\SuspensionId;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Somebody reads a row, the person it is about is erased meanwhile, and the row is saved: nothing
 * the erasure took away comes back (forum#184).
 */
final class ErasedDataNeverReturnsTest extends ModuleTestCase
{
    use BuildsCharacters;
    use BuildsForumContent;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private UserModel $person;

    private Category $category;

    private Discussion $discussion;

    private Post $personsPost;

    protected function setUp(): void
    {
        parent::setUp();

        $this->person = UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => 'Anita']);
        $this->category = $this->aCategory();
        [$this->discussion, $this->personsPost] = $this->aDiscussion($this->category, authorId: $this->person->id);
    }

    public function test_saving_a_post_whose_words_did_not_change_keeps_the_text_stored_meanwhile(): void
    {
        $posts = app(PostRepositoryInterface::class);
        $read = $posts->findOrFail($this->personsPost->id());
        DB::table('forum_posts')->where('id', $read->id()->value)->update(['plain_text' => 'Hola @Anónimo']);

        $read->hide('Fuera de lugar');
        $posts->save($read);

        $row = DB::table('forum_posts')->where('id', $read->id()->value)->sole();
        $this->assertSame('hidden', $row->status);
        $this->assertSame('Hola @Anónimo', $row->plain_text);
    }

    public function test_a_mention_written_while_the_person_is_erased_is_stored_with_the_anonymous_name(): void
    {
        $body = $this->mentioning('Hola @Anita');
        $this->anonymizeWhenTheNextTransactionStarts();

        $post = app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), null, $body, new DateTimeImmutable, needsApproval: false);

        $this->assertSame('Hola @Anónimo', DB::table('forum_posts')->where('id', $post->id()->value)->value('plain_text'));
    }

    public function test_an_edit_that_mentions_the_person_is_stored_with_the_anonymous_name(): void
    {
        $post = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $body = $this->mentioning('Hola @Anita');
        $this->anonymizeWhenTheNextTransactionStarts();

        app(ForumWriter::class)->editPost($post->id(), $body, null, new DateTimeImmutable);

        $this->assertSame('Hola @Anónimo', DB::table('forum_posts')->where('id', $post->id()->value)->value('plain_text'));
    }

    public function test_a_quotation_of_words_taken_away_meanwhile_is_refused(): void
    {
        $quote = new PostBody(['type' => 'doc', 'content' => [[
            'type' => 'postQuote',
            'attrs' => ['postId' => $this->personsPost->id()->value],
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Primer mensaje']]]],
        ]]], '> Primer mensaje');
        $this->whenTheNextTransactionStarts(function (): void {
            $this->anonymize();
            DB::table('forum_posts')->where('id', $this->personsPost->id()->value)->update(['plain_text' => '[dato retirado]']);
        });

        $this->expectException(InvalidDocumentException::class);

        app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), null, $quote, new DateTimeImmutable, needsApproval: false);
    }

    public function test_an_edit_keeps_the_quotation_an_erasure_left_and_never_the_one_it_changed(): void
    {
        $quoting = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $this->store($quoting->id(), $this->quoting('Escribid a [dato retirado]'));
        $this->anonymize();
        // Emptied by the erasure, since readers did not see it
        $this->store($this->personsPost->id(), PostBody::empty());

        $edited = app(ForumWriter::class)->editPost($quoting->id(), $this->quoting('Escribid a [dato retirado]', 'Vale'), null, new DateTimeImmutable);
        $this->assertStringContainsString('Vale', $edited->body()->plainText);

        $this->expectException(InvalidDocumentException::class);

        app(ForumWriter::class)->editPost($quoting->id(), $this->quoting('Escribid a ana@example.test', 'Vale'), null, new DateTimeImmutable);
    }

    /** The edit was built from what the post said before the erasure went through it */
    #[DataProvider('whatTheErasureLeavesOfTheQuotedPost')]
    public function test_an_edit_that_waited_for_the_erasure_does_not_bring_the_quoted_words_back(bool $deleted): void
    {
        $quoted = app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), $this->person->id, self::aBody('Escribid a ana@example.test'), new DateTimeImmutable('2026-11-10 18:00:00'), needsApproval: false);
        $quoting = $this->aReply($this->discussion, '2026-11-10 19:00:00');
        $this->store($quoting->id(), $this->quoting('Escribid a ana@example.test', of: $quoted));
        $body = $this->quoting('Escribid a ana@example.test', 'Vale', $quoted);
        $this->whenTheNextTransactionStarts(function () use ($quoting, $quoted, $deleted): void {
            $this->anonymize();
            $this->store($quoting->id(), $this->quoting('Escribid a [dato retirado]', of: $quoted));
            $deleted
                ? DB::table('forum_posts')->where('id', $quoted->id()->value)->delete()
                : $this->store($quoted->id(), PostBody::empty());
        });

        try {
            app(ForumWriter::class)->editPost($quoting->id(), $body, null, new DateTimeImmutable);
            $this->fail('An edit gave back the words the erasure took out of a quotation');
        } catch (InvalidDocumentException $exception) {
            $this->assertSame(InvalidDocumentException::INVALID_QUOTE, $exception->reason);
        }

        $this->assertStringNotContainsString('Vale', (string) DB::table('forum_posts')->where('id', $quoting->id()->value)->value('body'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function whatTheErasureLeavesOfTheQuotedPost(): iterable
    {
        yield 'its place' => [false];
        yield 'nothing' => [true];
    }

    public function test_the_person_writes_nothing_once_erased(): void
    {
        $this->anonymizeWhenTheNextTransactionStarts();

        $this->expectException(ForumActionDeniedException::class);

        app(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), $this->person->id, self::aBody('Soy Ana'), new DateTimeImmutable, needsApproval: false);
    }

    public function test_an_edit_opened_before_the_erasure_is_refused(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $opened = $this->personsPost->body()->fingerprint();
        $this->anonymize();
        $this->rewrite($this->personsPost->id(), 'Escribidme a [dato retirado]');

        foreach ([null, $opened] as $basedOn) {
            try {
                app(ForumModeration::class)->editPost($moderator, $this->personsPost->id(), self::aBody('Escribidme a ana@example.test'), $basedOn);
                $this->fail('An old form gave back what the erasure took away');
            } catch (ModerationRefusedException $exception) {
                $this->assertSame(ModerationRefusedException::POST_CHANGED, $exception->reason);
            }
        }

        $current = app(PostRepositoryInterface::class)->findOrFail($this->personsPost->id())->body()->fingerprint();
        $edited = app(ForumModeration::class)->editPost($moderator, $this->personsPost->id(), self::aBody('Escribidme'), $current);
        $this->assertSame('Escribidme', $edited->body()->plainText);
    }

    public function test_settling_a_report_erased_meanwhile_does_not_bring_it_back(): void
    {
        $id = (string) Str::uuid();
        DB::table('forum_reports')->insert(['id' => $id, 'post_id' => $this->personsPost->id()->value, 'reporter_id' => $this->person->id, 'reason' => 'spam', 'note' => 'Soy Ana', 'created_at' => now()]);
        $reports = app(ReportRepositoryInterface::class);
        [$read] = $reports->openOf($this->personsPost->id());
        $read->resolve(ReportResolution::NoAction, null, new DateTimeImmutable);

        DB::table('forum_reports')->where('id', $id)->update(['reporter_id' => null, 'note' => null]);
        $reports->save($read);
        $row = DB::table('forum_reports')->where('id', $id)->sole();
        $this->assertSame('no_action', $row->resolution);
        $this->assertNull($row->reporter_id);
        $this->assertNull($row->note);

        DB::table('forum_reports')->where('id', $id)->delete();
        $reports->save($read);
        $this->assertSame(0, DB::table('forum_reports')->count());
    }

    public function test_lifting_a_suspension_keeps_the_reason_stored_meanwhile(): void
    {
        $suspensions = app(SuspensionRepositoryInterface::class);
        $suspension = new Suspension(SuspensionId::generate(), $this->person->id, null, 'Ana insultó a Luis', new DateTimeImmutable('-1 day'), null);
        $suspensions->save($suspension);
        DB::table('forum_suspensions')->update(['reason' => 'Motivo retirado']);

        $suspension->lift(null, new DateTimeImmutable);
        $suspensions->save($suspension);

        $row = DB::table('forum_suspensions')->sole();
        $this->assertSame('Motivo retirado', $row->reason);
        $this->assertNotNull($row->lifted_at);
    }

    public function test_an_erased_account_is_not_suspended_nor_given_a_title(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);

        $this->anonymizeWhenTheNextTransactionStarts();
        try {
            app(MemberTitleService::class)->change($moderator, $this->person->id, 'Bardo');
            $this->fail('An erased account was given a title');
        } catch (ModerationRefusedException) {
            $this->assertSame(0, DB::table('forum_member_titles')->count());
        }

        DB::table('users')->where('id', $this->person->id)->update(['anonymized_at' => null]);
        $this->anonymizeWhenTheNextTransactionStarts();
        try {
            app(SuspensionService::class)->suspend($moderator, $this->person->id, 'Ana insultó a Luis', null);
            $this->fail('An erased account was suspended');
        } catch (ModerationRefusedException) {
            $this->assertSame(0, DB::table('forum_suspensions')->count());
        }
    }

    public function test_an_open_form_does_not_give_an_erased_character_its_details_back(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $character = $this->aCharacterOf($this->person->id, 'Arwen');
        $this->whenTheNextTransactionStarts(function () use ($character): void {
            $this->anonymize();
            DB::table('forum_characters')->where('id', $character->id()->value)->update(['description' => null, 'retired_at' => now(), 'retirement_locked' => true]);
        });

        try {
            app(CharacterService::class)->update($moderator, $character->id()->value, new CharacterInputDTO('Arwen', 'La interpreta Ana Pérez', null, null, false));
            $this->fail('An old form gave the character its description back, or said it did');
        } catch (InvalidCharacterException $exception) {
            $this->assertSame(['name_changed', 'description'], [$exception->reason, $exception->field]);
        }

        $stored = app(CharacterRepositoryInterface::class)->findOrFail($character->id());
        $this->assertStringNotContainsString('Ana', (string) $stored->description());
        $this->assertSame(0, DB::table('forum_moderation_log')->count());
    }

    public function test_an_open_form_does_not_give_an_erased_character_its_name_back(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $character = $this->aCharacterOf($this->person->id, 'Personaje sin nombre');
        $this->anonymize();

        try {
            app(CharacterService::class)->update($moderator, $character->id()->value, new CharacterInputDTO('Ana Pérez', null, null, null, false));
            $this->fail('An old form gave the character its name back, or said it did');
        } catch (InvalidCharacterException $exception) {
            $this->assertSame(['name_changed', 'name'], [$exception->reason, $exception->field]);
        }

        $this->assertSame('Personaje sin nombre', app(CharacterRepositoryInterface::class)->findOrFail($character->id())->name());
        $this->assertSame(0, DB::table('forum_moderation_log')->count());

        app(CharacterService::class)->update($moderator, $character->id()->value, new CharacterInputDTO(' Personaje sin nombre ', null, null, null, false));
        $this->assertSame(1, DB::table('forum_moderation_log')->count());
    }

    public function test_deleting_a_character_erased_meanwhile_logs_the_name_it_was_left_with(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $character = $this->aCharacterOf($this->person->id, 'Ana Pérez');
        $this->whenTheNextTransactionStarts(function (): void {
            $this->anonymize();
            DB::table('forum_characters')->update(['name' => 'Personaje sin nombre']);
        });

        app(CharacterService::class)->delete($moderator, $character->id()->value);

        $this->assertSame(1, DB::table('forum_moderation_log')->count());
        $this->assertNothingLoggedNames('Ana');
    }

    public function test_a_rename_opened_before_the_erasure_is_refused(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $moderation = app(ForumModeration::class);
        $this->eraseTitle();

        foreach (['Mesa de Ana Pérez', null] as $from) {
            try {
                $moderation->rename($moderator, $this->discussion->id(), 'Mesa de Ana Pérez (viernes)', $from);
                $this->fail('An old form gave the title its name back');
            } catch (ModerationRefusedException $exception) {
                $this->assertSame(ModerationRefusedException::TITLE_CHANGED, $exception->reason);
            }
        }
        $this->assertSame('Mesa de [dato retirado]', DB::table('forum_discussions')->value('title'));

        $renamed = $moderation->rename($moderator, $this->discussion->id(), 'Mesa del viernes', 'Mesa de [dato retirado]');
        $this->assertSame('Mesa del viernes', $renamed->title()->value);
        $this->assertNothingLoggedNames('Ana');
    }

    /**
     * The new discussion becomes hers, with whatever title was written while she was still there.
     */
    public function test_splitting_a_discussion_erased_meanwhile_is_refused(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        [$discussion] = $this->aDiscussion($this->category);
        $body = self::aBody('Hola');
        app(ForumWriter::class)->reply($discussion->id(), PostId::generate(), strtolower($this->person->id), $body, new DateTimeImmutable, needsApproval: false);
        $split = fn (string $title): Discussion => app(ForumModeration::class)->split($moderator, $discussion->id(), [2], $title, $this->category->id());
        $this->anonymizeWhenTheNextTransactionStarts();

        try {
            $split('Mesa de Ana Pérez');
            $this->fail('It was split.');
        } catch (ModerationRefusedException $exception) {
            $this->assertSame(ModerationRefusedException::TITLE_CHANGED, $exception->reason);
        }
        $this->assertSame(0, DB::table('forum_discussions')->where('title', 'like', '%Ana P%')->count());
        $this->assertNothingLoggedNames('Ana Pérez');

        // Asked for once she is gone, the title is what moderation decides
        $this->assertSame('Aparte', $split('Aparte')->title()->value);
    }

    public function test_a_rename_of_somebody_who_is_still_there_needs_nothing_more(): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);

        $renamed = app(ForumModeration::class)->rename($moderator, $this->discussion->id(), 'Mesa del viernes');

        $this->assertSame('Mesa del viernes', $renamed->title()->value);
    }

    /**
     * The discussion is read, its author erased, and only then is what was done logged.
     *
     * @param  Closure(ForumModeration, UserModel, Discussion, Post, Discussion): mixed  $act
     */
    #[DataProvider('actionsLogged')]
    public function test_the_log_copies_the_title_as_it_is_once_the_discussion_is_held(string $status, Closure $act): void
    {
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        [$other] = $this->aDiscussion($this->category, '2026-11-10 18:30:00', title: 'Otro tema');
        $reply = $this->aReply($this->discussion, '2026-11-10 19:00:00', needsApproval: $status === 'pending');
        DB::table('forum_posts')->where('id', $reply->id()->value)->update(['status' => $status]);
        DB::table('forum_reports')->insert(['id' => (string) Str::uuid(), 'post_id' => $reply->id()->value, 'reason' => 'spam', 'created_at' => now()]);
        $this->retitle('Mesa de Ana Pérez');
        $this->whenTheNextTransactionStarts($this->eraseTitle(...));

        $act(app(ForumModeration::class), $moderator, $this->discussion, $reply, $other);

        $this->assertGreaterThan(0, DB::table('forum_moderation_log')->count());
        $this->assertNothingLoggedNames('Ana');
    }

    /**
     * @return iterable<string, array{string, Closure}>
     */
    public static function actionsLogged(): iterable
    {
        $actions = [
            'pin' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d) => $m->pin($by, $d->id())],
            'hide the discussion' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d) => $m->hide($by, $d->id(), 'Spam')],
            'delete the discussion' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d) => $m->delete($by, $d->id(), 'Spam')],
            'hide a post' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->hidePost($by, $p->id(), 'Fuera de lugar')],
            'show a post' => ['hidden', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->showPost($by, $p->id())],
            'empty a post' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->emptyPost($by, $p->id(), 'Spam')],
            'edit a post' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->editPost($by, $p->id(), self::aBody('Otra cosa'))],
            'approve a post' => ['pending', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->approve($by, $p->id())],
            'reject a post' => ['pending', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->reject($by, $p->id(), 'Spam')],
            'settle reports' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p) => $m->settleReports($by, $p->id(), ReportResolution::NoAction)],
            'split' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d) => $m->split($by, $d->id(), [2], 'Aparte', $d->categoryId())],
            'merge into another' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p, Discussion $other) => $m->merge($by, $d->id(), $other->id())],
            'merge another into it' => ['visible', static fn (ForumModeration $m, UserModel $by, Discussion $d, Post $p, Discussion $other) => $m->merge($by, $other->id(), $d->id())],
        ];

        yield from $actions;
    }

    private function retitle(string $title): void
    {
        DB::table('forum_discussions')->where('id', $this->discussion->id()->value)->update(['title' => $title]);
    }

    private function eraseTitle(): void
    {
        $this->anonymize();
        $this->retitle('Mesa de [dato retirado]');
    }

    private function assertNothingLoggedNames(string $name): void
    {
        $logged = json_encode(DB::table('forum_moderation_log')->pluck('details')->map(static fn (mixed $details): mixed => json_decode((string) $details, true))->all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($name, (string) $logged);
    }

    private function mentioning(string $text): PostBody
    {
        return new PostBody(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Hola '],
            ['type' => 'mention', 'attrs' => ['id' => strtolower($this->person->id)]],
        ]]]], $text);
    }

    private function quoting(string $words, ?string $said = null, ?Post $of = null): PostBody
    {
        $paragraph = static fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];

        return new PostBody(['type' => 'doc', 'content' => [
            ['type' => 'postQuote', 'attrs' => ['postId' => ($of ?? $this->personsPost)->id()->value], 'content' => [$paragraph($words)]],
            ...($said === null ? [] : [$paragraph($said)]),
        ]], "> {$words}".($said === null ? '' : "\n{$said}"));
    }

    private function rewrite(PostId $id, string $text): void
    {
        $this->store($id, self::aBody($text));
    }

    private function store(PostId $id, PostBody $body): void
    {
        DB::table('forum_posts')->where('id', $id->value)->update(['body' => json_encode($body->document), 'plain_text' => $body->plainText]);
    }

    private function anonymize(): void
    {
        DB::table('users')->where('id', $this->person->id)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
    }

    private function anonymizeWhenTheNextTransactionStarts(): void
    {
        $this->whenTheNextTransactionStarts($this->anonymize(...));
    }

    /** What another process commits between the first reads of an action and its transaction */
    private function whenTheNextTransactionStarts(Closure $change): void
    {
        $pending = true;
        Event::listen(TransactionBeginning::class, static function () use (&$pending, $change): void {
            if ($pending) {
                $pending = false;
                $change();
            }
        });
    }
}
