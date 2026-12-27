<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\PersonalData;

use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Contracts\CharacterPortraitStorageInterface;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\DTOs\CharacterInputDTO;
use Modules\Forum\Application\DTOs\SpeakerChoice;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\CharacterService;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\ReportService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\FollowLevel;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\Exceptions\InvalidCharacterException;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\PersonalData\ErasedAccountsCleaner;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * What an erasure left for the night after, or for as long as a notice lasts (forum#202, forum#231). Ana
 * erases her account through the core, as she would.
 */
final class ErasureDetailsTest extends ModuleTestCase
{
    use SeedsPersonalData;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $category;

    private UserModel $ana;

    private UserModel $luis;

    private UserModel $follower;

    private UserModel $moderator;

    private Discussion $discussion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        // Far from the hour the digest goes out
        $this->travelTo(CarbonImmutable::parse('2026-12-01 18:00:00', 'UTC'));
        $this->category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        // Without a public name, the notices of what she writes as a character declare no account
        $this->ana = UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => null]);
        $this->luis = UserModel::factory()->create(['name' => 'Luis Gómez', 'display_name' => 'Luis']);
        $this->follower = $this->anAccount();
        $this->moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $this->app->make(MailPreferenceServiceInterface::class)->update($this->follower, [ForumMailCategories::REPLIES => MailDelivery::Digest]);
        [$this->discussion] = $this->aDiscussion($this->category, authorId: $this->luis->id, title: 'La tumba');
        $this->follow($this->discussion);
    }

    public function test_a_character_only_used_while_awaiting_approval_or_in_an_earlier_version_goes_at_once(): void
    {
        $pending = $this->aCharacterOf($this->ana->id, 'Arwen');
        $before = $this->aCharacterOf($this->ana->id, 'Boromir');
        $speaking = $this->aCharacterOf($this->ana->id, 'Celeborn');
        $this->replyBy($this->ana, 'Espera', $pending->id(), needsApproval: true);
        $post = $this->replyBy($this->ana, 'Hola', $speaking->id());
        $this->aRevision($post->id()->value, self::aBody('Antes')->document, 'Antes', $this->ana->id);
        DB::table('forum_post_revisions')->update(['character_id' => $before->id()->value]);

        $this->eraseAna();

        $this->assertSame([$speaking->id()->value], DB::table('forum_characters')->pluck('id')->all());
        $this->assertSame(['cleaned' => 0, 'failed' => 0], $this->app->make(ErasedAccountsCleaner::class)->clean());
    }

    public function test_the_nightly_task_goes_over_the_sources_in_the_order_of_the_core(): void
    {
        $this->app->make(FollowsInterface::class)->setDiscussionLevel($this->ana->id, $this->discussion->id(), FollowLevel::Following, CarbonImmutable::now());
        $this->aCharacterOf($this->ana->id);
        $this->aLogEntry(['subject_user_id' => $this->ana->id, 'reason' => 'Vive en mi calle']);
        $post = $this->replyBy($this->ana, 'Espera', needsApproval: true);
        DB::table('users')->where('id', $this->ana->id)->update(['anonymized_at' => now()->addMinute()]);
        $order = [];
        DB::listen(static function (QueryExecuted $query) use (&$order): void {
            foreach (['delete from "forum_discussion_follows"', 'delete from "forum_characters"', 'update "forum_moderation_log"', 'delete from "forum_posts"'] as $write) {
                if (str_starts_with($query->sql, $write)) {
                    $order[] = $write;
                }
            }
        });

        $this->assertSame(['cleaned' => 1, 'failed' => 0], $this->app->make(ErasedAccountsCleaner::class)->clean());

        $this->assertDatabaseMissing('forum_posts', ['id' => $post->id()->value]);
        $this->assertSame(['delete from "forum_discussion_follows"', 'delete from "forum_characters"', 'update "forum_moderation_log"', 'delete from "forum_posts"'], $order);
    }

    /**
     * @return iterable<string, array{CharacterInputDTO, string}>
     */
    public static function givenBack(): iterable
    {
        yield 'a description' => [new CharacterInputDTO('Arwen', 'La interpreta Ana Pérez', null, null, false), 'description'];
        yield 'a portrait' => [new CharacterInputDTO('Arwen', null, null, 'imagen', false), 'portrait'];
        yield 'another name' => [new CharacterInputDTO('Ana Pérez', null, null, 'imagen', false), 'name'];
    }

    #[DataProvider('givenBack')]
    public function test_nothing_is_given_back_to_an_erased_character_nor_uploaded_for_it(CharacterInputDTO $input, string $field): void
    {
        $this->app->instance(CharacterPortraitStorageInterface::class, new class implements CharacterPortraitStorageInterface
        {
            public function store(string $contents, string $extension): string
            {
                throw new RuntimeException('Stored');
            }

            public function url(string $path): ?string
            {
                return null;
            }
        });
        $character = $this->aCharacterOf($this->ana->id, 'Arwen');
        DB::table('users')->where('id', $this->ana->id)->update(['anonymized_at' => now()]);

        try {
            $this->app->make(CharacterService::class)->update($this->moderator, $character->id()->value, $input);
            $this->fail('It was said to be saved.');
        } catch (InvalidCharacterException $exception) {
            $this->assertSame([InvalidCharacterException::NAME_CHANGED, $field], [$exception->reason, $exception->field]);
        }
        $this->assertSame(0, DB::table('forum_moderation_log')->count());
    }

    public function test_the_portrait_of_an_erased_character_may_still_be_taken_away(): void
    {
        $character = $this->aCharacterOf($this->ana->id, 'Arwen');
        DB::table('forum_characters')->update(['portrait_path' => 'forum/characters/2026/12/1c2d3e4f-5a6b-4c7d-8e9f-0a1b2c3d4e5f.jpg']);
        DB::table('users')->where('id', $this->ana->id)->update(['anonymized_at' => now()]);

        $this->app->make(CharacterService::class)->update($this->moderator, $character->id()->value, new CharacterInputDTO('Arwen', null, null, null, true));

        $this->assertNull(DB::table('forum_characters')->value('portrait_path'));
        $this->assertSame(1, DB::table('forum_moderation_log')->count());
    }

    public function test_what_an_earlier_version_said_goes_from_the_bell(): void
    {
        $arwen = $this->aCharacterOf($this->ana->id, 'Arwen');
        $post = $this->replyBy($this->ana, 'Soy Ana Pérez', $arwen->id());
        $this->travel(5)->days();
        $this->app->make(ForumWriter::class)->editPost($post->id(), self::aBody('Hola'), $this->ana->id, CarbonImmutable::now());
        $this->assertSame(1, $this->told('%Ana Pérez%'));

        $this->eraseAna();

        $this->assertSame(0, $this->told('%Ana Pérez%'));
    }

    public function test_the_name_of_a_character_called_as_its_owner_goes_from_the_bell_and_others_stay(): void
    {
        $namesake = $this->aCharacterOf($this->ana->id, 'Ana Pérez');
        $arwen = $this->aCharacterOf($this->ana->id, 'Arwen');
        [$elsewhere] = $this->aDiscussion($this->category, authorId: $this->luis->id, title: 'Otro tema');
        $this->follow($elsewhere);
        $this->replyBy($this->ana, 'Hola', $namesake->id());
        $this->replyBy($this->ana, 'Hola', $arwen->id(), in: $elsewhere);
        $this->travel(5)->days();
        $this->assertSame([1, 1], [$this->told('Ana Pérez %'), $this->told('Arwen %')]);

        $this->eraseAna();

        $this->assertSame([0, 1], [$this->told('Ana Pérez %'), $this->told('Arwen %')]);
    }

    public function test_the_name_of_the_character_it_spoke_as_before_an_edit_goes_too(): void
    {
        $namesake = $this->aCharacterOf($this->ana->id, 'Ana Pérez');
        $arwen = $this->aCharacterOf($this->ana->id, 'Arwen');
        $post = $this->replyBy($this->ana, 'Hola', $namesake->id());
        $this->travel(5)->days();
        $this->app->make(ForumWriter::class)->editPost($post->id(), self::aBody('Hola'), $this->ana->id, CarbonImmutable::now(), SpeakerChoice::as($arwen->id()));
        $this->assertSame(1, $this->told('Ana Pérez %'));

        $this->eraseAna();

        $this->assertSame(0, $this->told('Ana Pérez %'));
    }

    public function test_the_title_that_named_her_goes_from_what_was_told_of_others_there(): void
    {
        [$hers] = $this->aDiscussion($this->category, authorId: $this->ana->id, title: 'Mesa de Ana Pérez');
        $this->follow($hers);
        $reply = $this->replyBy($this->luis, 'Me apunto', in: $hers);
        $this->replyBy($this->luis, 'Otra cosa');
        $this->app->make(ReportService::class)->report($this->follower, $reply->id(), ReportReason::Spam, null);
        // The follower's bell and the moderator's, who hears of the report
        $this->assertSame(2, $this->told('%Mesa de Ana Pérez%'));

        $this->eraseAna();

        $this->assertSame(0, $this->told('%Ana Pérez%'));
        $this->assertSame(1, $this->told('Luis ha respondido en "La tumba"'));
        $this->assertSame(['Luis ha respondido en "La tumba"', 'Luis ha respondido en "Mesa de [dato retirado]"'], $this->lines());
    }

    /**
     * Nothing tells the title apart by then: the discussion has another one, or is gone.
     *
     * @return iterable<string, array{Closure(ForumModeration, UserModel, Discussion, Discussion): mixed}>
     */
    public static function titlesLeftBehind(): iterable
    {
        yield 'renamed' => [static fn (ForumModeration $moderation, UserModel $moderator, Discussion $hers): mixed => $moderation->rename($moderator, $hers->id(), 'Mesa nueva')];
        yield 'merged' => [static fn (ForumModeration $moderation, UserModel $moderator, Discussion $hers, Discussion $other): mixed => $moderation->merge($moderator, $hers->id(), $other->id())];
        yield 'as it was' => [static fn (): mixed => null];
    }

    /**
     * @param  Closure(ForumModeration, UserModel, Discussion, Discussion): mixed  $leave
     */
    #[DataProvider('titlesLeftBehind')]
    public function test_a_title_that_named_her_goes_from_the_bell_whatever_became_of_it(Closure $leave): void
    {
        [$hers] = $this->aDiscussion($this->category, authorId: $this->ana->id, title: 'Mesa de Ana Pérez');
        $this->follow($hers);
        $moderation = $this->app->make(ForumModeration::class);
        $hidden = $this->replyBy($this->luis, 'Spam', in: $hers);
        // Luis is told why, and where
        $moderation->hidePost($this->moderator, $hidden->id(), 'Es publicidad');
        $shown = $this->replyBy($this->luis, 'Me apunto', in: $hers);
        $this->app->make(ReportService::class)->report($this->follower, $shown->id(), ReportReason::Spam, null);
        $this->assertSame(3, $this->told('%Mesa de Ana Pérez%'));
        $leave($moderation, $this->moderator, $hers, $this->discussion);
        $this->assertSame(3, $this->told('%Mesa de Ana Pérez%'));

        $this->eraseAna();

        $this->assertSame(0, $this->told('%Ana Pérez%'));
    }

    public function test_what_moderation_told_another_stays_when_the_title_does_not_name_her(): void
    {
        [$hers] = $this->aDiscussion($this->category, authorId: $this->ana->id, title: 'La mina');
        $this->app->make(ForumModeration::class)->hidePost($this->moderator, $this->replyBy($this->luis, 'Spam', in: $hers)->id(), 'Es publicidad');

        $this->eraseAna();

        $this->assertSame(1, $this->told('%La mina%'));
    }

    public function test_the_name_her_character_had_goes_from_the_bell_once_it_has_another(): void
    {
        $namesake = $this->aCharacterOf($this->ana->id, 'Ana Pérez');
        $this->replyBy($this->ana, 'Hola', $namesake->id());
        $this->app->make(CharacterService::class)->update($this->ana, $namesake->id()->value, new CharacterInputDTO('Arwen', null, null));
        $this->travel(5)->days();
        $this->assertSame(1, $this->told('Ana Pérez %'));

        $this->eraseAna();

        $this->assertSame(0, $this->told('Ana Pérez %'));
    }

    public function test_the_line_of_the_digest_her_reply_had_is_written_again_without_her_name(): void
    {
        $this->ana->update(['display_name' => 'Anita']);
        $this->replyBy($this->ana, 'Hola');
        $this->replyBy($this->luis, 'Me apunto');
        $this->assertSame(['Anita ha respondido en "La tumba"'], $this->lines());

        $this->eraseAna();

        $this->assertSame(['Anónimo ha respondido en "La tumba"'], $this->lines());
    }

    public function test_an_erased_account_does_not_follow_nor_read_where_its_discussion_goes(): void
    {
        $follows = $this->app->make(FollowsInterface::class);
        $this->replyBy($this->luis, 'Se separa');
        [$into] = $this->aDiscussion($this->category, authorId: $this->luis->id, title: 'Destino');
        $follows->setDiscussionLevel($this->ana->id, $this->discussion->id(), FollowLevel::Following, CarbonImmutable::now());
        DB::table('forum_discussion_reads')->insert(['user_id' => $this->ana->id, 'discussion_id' => $this->discussion->id()->value, 'last_read_number' => 2, 'read_at' => now()]);
        DB::table('users')->where('id', $this->ana->id)->update(['anonymized_at' => now()]);

        $moderation = $this->app->make(ForumModeration::class);
        $new = $moderation->split($this->moderator, $this->discussion->id(), [2], 'Aparte', $this->category->id());
        $moderation->merge($this->moderator, $this->discussion->id(), $into->id());

        foreach ([$new->id(), $into->id()] as $id) {
            $this->assertNull($follows->discussionLevel($this->ana->id, $id));
            $this->assertSame(FollowLevel::Following, $follows->discussionLevel(strtolower((string) $this->follower->id), $id));
            $this->assertDatabaseMissing('forum_discussion_reads', ['user_id' => $this->ana->id, 'discussion_id' => $id->value]);
        }
    }

    private function eraseAna(): void
    {
        $this->app->make(UserServiceInterface::class)->anonymize((string) $this->ana->id);
    }

    private function follow(Discussion $discussion): void
    {
        $this->app->make(FollowsInterface::class)->setDiscussionLevel(strtolower((string) $this->follower->id), $discussion->id(), FollowLevel::Following, CarbonImmutable::now());
    }

    /** Notices of the bell whose title or text is like it */
    private function told(string $like): int
    {
        return DB::table('site_notifications')->where(static fn ($query) => $query->where('title', 'like', $like)->orWhere('body', 'like', $like))->count();
    }

    /**
     * @return list<mixed>
     */
    private function lines(): array
    {
        return array_values(DB::table('user_mail_digest_items')->where('category', ForumMailCategories::REPLIES)->orderBy('line')->pluck('line')->all());
    }

    private function replyBy(UserModel $author, string $text, ?CharacterId $as = null, ?Discussion $in = null, bool $needsApproval = false): Post
    {
        return $this->app->make(ForumWriter::class)->reply(($in ?? $this->discussion)->id(), PostId::generate(), strtolower((string) $author->id), self::aBody($text), CarbonImmutable::now(), $needsApproval, characterId: $as);
    }
}
