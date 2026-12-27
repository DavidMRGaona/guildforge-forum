<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PersonalData;

use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\ValueObjects\DiscussionTitle;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Tests\Support\RecordingFileReleaser;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class PostsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(PostsPersonalDataSource::class);
    }

    protected function personalDataTables(): array
    {
        return ['forum_posts', 'forum_post_revisions', 'forum_discussions', 'forum_dice_rolls', 'forum_embeds'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $id = $this->accountOf($subject);
        $category = $this->aCategory('c-'.strtolower(Str::random(8)));
        [$discussion, $opening] = $this->aDiscussion($category, authorId: $id, title: "Mesa de {$person->name()}");

        // Seen by everybody: it stays, without what names the person, however it is written
        $signed = self::aBody("Un saludo, {$person->name()}. ".trim($person->email));
        $this->rewrite($opening->id()->value, ['type' => 'doc', 'content' => [
            ...$signed->document['content'],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => $person->firstName.' '],
                ['type' => 'text', 'text' => $person->lastName, 'marks' => [['type' => 'bold']]],
                ['type' => 'text', 'text' => ' escribe', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'mailto:'.$person->normalisedEmail()]]]],
            ]],
            ['type' => 'image', 'attrs' => ['origin' => 'upload', 'src' => 'forum/posts/2026/11/0b6f1d7e-3c1a-4f0e-9a51-6f1e2d3c4b5a.webp', 'path' => null, 'alt' => "Foto de {$person->name()}"]],
            ['type' => 'embed', 'attrs' => ['service' => 'youtube', 'id' => 'v'.strtolower($person->firstName)[1].Str::random(8)]],
        ]], $signed->plainText);

        // Read by moderation alone: its words go
        $words = "Llamadme al {$person->phone}, soy {$person->firstName}";
        foreach (['hidden', 'deleted'] as $status) {
            $post = $this->aPostOf($id, $discussion, $words);
            DB::table('forum_posts')->where('id', $post->id()->value)->update(['status' => $status, 'hidden_reason' => $status === 'hidden' ? "{$person->firstName} da su teléfono" : null, 'deleted_at' => $status === 'deleted' ? now() : null]);
        }
        $this->aPostOf($id, $discussion, $words, pending: true);
        $this->aRevision($opening->id()->value, self::aBody($words)->document, $words, $id);
        DB::table('forum_dice_rolls')->insert(['id' => (string) Str::uuid(), 'post_id' => $opening->id()->value, 'position' => 1, 'expression' => $person->name(), 'error' => 'unreadable', 'rolled_at' => now(), 'rolled_by' => $id]);

        // Other people's: who mentions them, now and before, and who quotes them
        $mention = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $id]]]]]];
        $mentioning = $this->aReply($discussion, '2026-11-10 20:00:00');
        $this->rewrite($mentioning->id()->value, $mention, "@{$person->name()}");
        $this->aRevision($mentioning->id()->value, $mention, "@{$person->name()}");
        $quote = ['type' => 'doc', 'content' => [['type' => 'postQuote', 'attrs' => ['postId' => $opening->id()->value], 'content' => $signed->document['content']]]];
        $quoting = $this->aReply($discussion, '2026-11-10 21:00:00');
        $this->rewrite($quoting->id()->value, $quote, "> {$signed->plainText}");
        $this->aRevision($quoting->id()->value, $quote, "> {$signed->plainText}");
        DB::table('forum_post_references')->insert(['source_post_id' => $quoting->id()->value, 'target_post_id' => $opening->id()->value, 'kind' => 'quote']);

        $embedded = array_column($this->embedsOf($opening->id()->value), 'id')[0];
        DB::table('forum_embeds')->insert(['id' => (string) Str::uuid(), 'service' => 'youtube', 'embed_id' => $embedded, 'available' => true, 'title' => 'Partida', 'author_name' => mb_strtoupper($person->name()), 'fetched_at' => now()]);
    }

    public function test_what_readers_see_stays_under_the_anonymous_name(): void
    {
        [$person, $subject, , $discussion, $opening] = $this->aPersonWithAPost('Quedamos el viernes. Ana Pérez');
        $quoting = $this->aQuoteOf($opening, $discussion, 'Quedamos el viernes. Ana Pérez');

        app(UserServiceInterface::class)->anonymize($person->id);

        $post = $this->row($opening);
        $this->assertSame('visible', $post->status);
        $this->assertSame($person->id, $post->author_id);
        $this->assertSame('Quedamos el viernes. [dato retirado]', $post->plain_text);
        $this->assertSame('> Quedamos el viernes. [dato retirado]', $this->row($quoting)->plain_text);
        $this->assertNull($post->edited_at);
        $this->assertTrue($this->personalDataSource()->exportFor($subject)->records !== []);
    }

    public function test_a_public_name_of_one_word_and_words_like_the_name_are_left_alone(): void
    {
        $person = UserModel::factory()->create(['name' => 'Ana Sol', 'display_name' => 'Sol', 'email' => 'sol@example.test']);
        [, $post] = $this->aDiscussion($this->aCategory(), authorId: $person->id);
        // Somebody else's channel, embedded by the person
        [, $embedding] = $this->aDiscussion($this->aCategory('videos'), authorId: $person->id);
        $this->rewrite($embedding->id()->value, ['type' => 'doc', 'content' => [['type' => 'embed', 'attrs' => ['service' => 'youtube', 'id' => 'dQw4w9WgXcQ']]]], '');
        DB::table('forum_embeds')->insert(['id' => (string) Str::uuid(), 'service' => 'youtube', 'embed_id' => 'dQw4w9WgXcQ', 'available' => true, 'title' => 'Partida', 'author_name' => 'Sol', 'fetched_at' => now()]);
        $text = 'Hace sol. Susana Soler y Ana traen dados. No escribáis a marisol@example.test';
        $this->rewrite($post->id()->value, self::aBody($text)->document, $text);

        $this->erase($person);

        $this->assertSame($text, $this->row($post)->plain_text);
        $this->assertSame('Sol', DB::table('forum_embeds')->value('author_name'));
    }

    #[DataProvider('textsOfAna')]
    public function test_only_her_address_and_full_name_go_whole_and_however_they_are_written(string $text, string $left): void
    {
        [$person, , , , $opening] = $this->aPersonWithAPost($text);

        $this->erase($person);

        $this->assertSame($left, $this->row($opening)->plain_text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsOfAna(): iterable
    {
        yield 'without accents or capitals' => ['soy ana perez, de siempre', 'soy [dato retirado], de siempre'];
        yield 'with other accents' => ['ÁNA PÈREZ', '[dato retirado]'];
        yield 'with the accent apart' => ["Ana Pe\u{0301}rez.", '[dato retirado].'];
        yield 'address in capitals' => ['Escribid a ANA@Example.test.', 'Escribid a [dato retirado].'];
        yield 'inside other words' => ['Mariana Pérez y Ana Pérezuela', 'Mariana Pérez y Ana Pérezuela'];
        yield 'inside another address' => ['mariana@example.test, ana@example.test.org', 'mariana@example.test, ana@example.test.org'];
        yield 'half of the name' => ['Ana y la señora Pérez', 'Ana y la señora Pérez'];
        yield 'a web address that holds hers goes whole' => ['Mirad (https://ejemplo.test/alta?para=ana@example.test&ok=1).', 'Mirad ([dato retirado]).'];
        yield 'a web address that holds her name encoded' => ['En https://ejemplo.test/?q=Ana%20P%C3%A9rez hay fotos', 'En [dato retirado] hay fotos'];
        yield 'a web address like her name is left whole' => ['En https://ejemplo.test/ana-perez hay fotos', 'En https://ejemplo.test/ana-perez hay fotos'];
    }

    public function test_nothing_of_somebody_with_the_same_name_changes(): void
    {
        [$person, $subject, $category, $discussion, $opening] = $this->aPersonWithAPost('Soy Ana Pérez');
        $other = UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => 'Ana Pérez', 'email' => 'otra@example.test']);
        [$theirs] = $this->aDiscussion($category, authorId: $other->id, title: 'Mesa de Ana Pérez');
        $signed = $this->aPostOf($other->id, $theirs, 'Firmado, Ana Pérez');
        $logged = $this->aLogEntry(['subject_user_id' => $other->id, 'discussion_id' => $theirs->id()->value, 'details' => json_encode(['discussion_title' => 'Mesa de Ana Pérez'])]);
        DB::table('forum_embeds')->insert(['id' => (string) Str::uuid(), 'service' => 'youtube', 'embed_id' => 'dQw4w9WgXcQ', 'available' => true, 'title' => 'Partida', 'author_name' => 'Ana Pérez', 'fetched_at' => now()]);
        // The person mentions the other one: a mention is of an account, not of a name
        $mention = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $other->id]], ['type' => 'text', 'text' => ' y Ana Pérez']]]]];
        $this->rewrite($opening->id()->value, $mention, '@Ana Pérez y Ana Pérez');

        app(UserServiceInterface::class)->anonymize($person->id);

        $this->assertSame('@Ana Pérez y [dato retirado]', $this->row($opening)->plain_text);
        $this->assertSame('Firmado, Ana Pérez', $this->row($signed)->plain_text);
        $this->assertSame('Mesa de Ana Pérez', DB::table('forum_discussions')->where('id', $theirs->id()->value)->value('title'));
        $this->assertStringContainsString('Mesa de Ana', (string) DB::table('forum_moderation_log')->where('id', $logged)->value('details'));
        $this->assertSame('Ana Pérez', DB::table('forum_embeds')->value('author_name'));

        // Once more, and nothing moves
        $before = $this->everything();
        $this->travel(1)->hours();
        DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));
        $this->assertEquals($before, $this->everything());
    }

    /**
     * @return array<string, list<object>>
     */
    private function everything(): array
    {
        $rows = [];
        foreach (['forum_posts', 'forum_post_revisions', 'forum_discussions', 'forum_embeds', 'forum_dice_rolls'] as $table) {
            $rows[$table] = array_values(DB::table($table)->orderBy('id')->get()->all());
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function embedsOf(string $postId): array
    {
        $body = json_decode((string) DB::table('forum_posts')->where('id', $postId)->value('body'), true);

        return array_values(array_map(static fn (array $node): array => $node['attrs'], array_filter($body['content'], static fn (array $node): bool => $node['type'] === 'embed')));
    }

    public function test_somebody_elses_words_are_only_changed_inside_a_quotation_of_the_person(): void
    {
        [$person, , , $discussion, $opening] = $this->aPersonWithAPost('Soy Ana Pérez');
        $quoting = $this->aReply($discussion, '2026-11-10 21:00:00');
        $this->rewrite($quoting->id()->value, ['type' => 'doc', 'content' => [
            ['type' => 'postQuote', 'attrs' => ['postId' => $opening->id()->value], 'content' => self::aBody('Soy Ana Pérez')->document['content']],
            ...self::aBody('Hola Ana Pérez')->document['content'],
        ]], "> Soy Ana Pérez\nHola Ana Pérez");
        DB::table('forum_post_references')->insert(['source_post_id' => $quoting->id()->value, 'target_post_id' => $opening->id()->value, 'kind' => 'quote']);

        $this->erase($person);

        $this->assertSame("> Soy [dato retirado]\nHola Ana Pérez", $this->row($quoting)->plain_text);
    }

    public function test_what_only_moderation_reads_goes_and_the_numbering_keeps_its_place(): void
    {
        [$person, , , $discussion, $opening] = $this->aPersonWithAPost('Hola');
        $hidden = $this->aPostOf($person->id, $discussion, 'Oculto');
        $deleted = $this->aPostOf($person->id, $discussion, 'Borrado');
        $pending = $this->aPostOf($person->id, $discussion, 'Pendiente', pending: true);
        DB::table('forum_posts')->where('id', $hidden->id()->value)->update(['status' => 'hidden', 'hidden_reason' => 'Fuera de lugar']);
        DB::table('forum_posts')->where('id', $deleted->id()->value)->update(['status' => 'deleted', 'deleted_at' => '2026-11-12 10:00:00']);
        $this->aRevision($opening->id()->value, self::aBody('Antes')->document, 'Antes', $person->id);
        $counters = $this->counters($discussion);

        $this->erase($person);

        foreach ([$hidden, $deleted] as $post) {
            $row = $this->row($post);
            $this->assertSame('deleted', $row->status);
            $this->assertSame('', $row->plain_text);
            $this->assertSame([], json_decode((string) $row->body, true)['content']);
            $this->assertNull($row->hidden_reason);
            $this->assertNotNull($row->content_purged_at);
            $this->assertSame($post->number()?->value, (int) $row->number);
        }
        $this->assertStringStartsWith('2026-11-12', (string) $this->row($deleted)->deleted_at);
        $this->assertFalse(DB::table('forum_posts')->where('id', $pending->id()->value)->exists());
        $this->assertSame(0, DB::table('forum_post_revisions')->count());
        $this->assertSame($counters, $this->counters($discussion));
    }

    public function test_a_discussion_that_still_awaits_approval_goes(): void
    {
        $person = $this->ana();
        [$waiting] = $this->aDiscussion($this->aCategory(), authorId: $person->id, needsApproval: true);

        $this->erase($person);

        $this->assertFalse(DB::table('forum_discussions')->where('id', $waiting->id()->value)->exists());
        $this->assertSame(0, DB::table('forum_posts')->count());
    }

    public function test_a_post_hidden_after_the_account_was_anonymized_is_moderations_to_decide(): void
    {
        [$person, $subject, , $discussion] = $this->aPersonWithAPost('Hola');
        $before = $this->aPostOf($person->id, $discussion, 'Oculto antes');
        $untold = $this->aPostOf($person->id, $discussion, 'Oculto sin que conste');
        $after = $this->aPostOf($person->id, $discussion, 'Oculto después');
        // When it was hidden is what the log says: the post may have changed since (moved, for one)
        DB::table('forum_posts')->whereIn('id', [$before->id()->value, $untold->id()->value, $after->id()->value])->update(['status' => 'hidden', 'updated_at' => '2026-11-15 10:00:00']);
        DB::table('users')->where('id', $person->id)->update(['anonymized_at' => '2026-11-13 10:00:00']);
        $this->aLogEntry(['subject_user_id' => $person->id, 'post_id' => $before->id()->value, 'created_at' => '2026-11-12 10:00:00']);
        $this->aLogEntry(['subject_user_id' => $person->id, 'post_id' => $after->id()->value, 'created_at' => '2026-11-14 10:00:00']);
        $this->assertSame([$person->id], $this->source()->accountsLeftBehind());

        $this->personalDataSource()->eraseFor($subject);

        $this->assertSame('', $this->row($before)->plain_text);
        $this->assertSame('', $this->row($untold)->plain_text);
        $this->assertSame('Oculto después', $this->row($after)->plain_text);
        $this->assertSame([], $this->source()->accountsLeftBehind());
    }

    public function test_what_the_person_wrote_in_discussions_moderation_hid_goes(): void
    {
        [$person, , $category, $discussion, $opening] = $this->aPersonWithAPost('Vivo en la calle Mayor');
        [$theirs] = $this->aDiscussion($category, title: 'De otra persona');
        $reply = $this->aPostOf($person->id, $theirs, 'Y yo');
        $others = $this->aReply($discussion, '2026-11-10 23:00:00');
        DB::table('forum_discussions')->update(['is_hidden' => true]);

        $this->erase($person);

        foreach ([$opening, $reply] as $post) {
            $this->assertSame(['deleted', ''], [$this->row($post)->status, $this->row($post)->plain_text]);
        }
        $this->assertSame('Respuesta', $this->row($others)->plain_text);
        $this->assertSame('Título retirado', DB::table('forum_discussions')->where('id', $discussion->id()->value)->value('title'));
        $this->assertSame('De otra persona', DB::table('forum_discussions')->where('id', $theirs->id()->value)->value('title'));
        $this->assertSame(1, (int) DB::table('forum_discussions')->where('id', $discussion->id()->value)->value('post_count'));
    }

    public function test_the_nightly_cleaning_finds_hidden_discussions_and_leaves_what_moderation_did_since(): void
    {
        [$person, , $category, $discussion, $opening] = $this->aPersonWithAPost('Vivo en la calle Mayor');
        [$later, $kept] = $this->aDiscussion($category, authorId: $person->id, title: 'Oculto después');
        [$renamed] = $this->aDiscussion($category, authorId: $person->id, title: 'Título de la moderación');
        DB::table('users')->where('id', $person->id)->update(['anonymized_at' => '2026-11-13 10:00:00']);
        DB::table('forum_discussions')->update(['is_hidden' => true]);
        $this->aLogEntry(['action' => 'discussion_hidden', 'discussion_id' => $discussion->id()->value, 'created_at' => '2026-11-12 10:00:00']);
        $this->aLogEntry(['action' => 'discussion_hidden', 'discussion_id' => $later->id()->value, 'created_at' => '2026-11-14 10:00:00']);
        $this->aLogEntry(['action' => 'discussion_renamed', 'discussion_id' => $renamed->id()->value, 'created_at' => '2026-11-14 10:00:00']);
        $this->assertSame([$person->id], $this->source()->accountsLeftBehind());

        $this->erase($person);

        $this->assertSame('', $this->row($opening)->plain_text);
        $this->assertSame('Primer mensaje', $this->row($kept)->plain_text);
        $this->assertSame(
            ['Oculto después', 'Título de la moderación', 'Título retirado'],
            DB::table('forum_discussions')->orderBy('title')->pluck('title')->all(),
        );
        $this->assertSame([], $this->source()->accountsLeftBehind());
    }

    public function test_a_discussion_shown_again_meanwhile_keeps_its_title_without_the_name(): void
    {
        [$person, , , $discussion, $opening] = $this->aPersonWithAPost('Soy Ana Pérez');
        DB::table('forum_discussions')->update(['is_hidden' => true, 'title' => 'Mesa de Ana Pérez']);
        // Another process shows it between the moment the erasure looks for hidden titles and the one it holds them
        $pending = true;
        DB::listen(static function (QueryExecuted $query) use (&$pending): void {
            if ($pending && str_contains($query->sql, '"title" != ?')) {
                $pending = false;
                DB::table('forum_discussions')->update(['is_hidden' => false]);
            }
        });

        $this->erase($person);

        $this->assertFalse($pending);
        $this->assertSame('Mesa de [dato retirado]', DB::table('forum_discussions')->where('id', $discussion->id()->value)->value('title'));
        $this->assertSame('Soy [dato retirado]', $this->row($opening)->plain_text);
    }

    public function test_a_post_that_came_to_a_hidden_discussion_after_the_erasure_is_moderations_to_decide(): void
    {
        [$person, , $category, $visible, $opening] = $this->aPersonWithAPost('A la vista');
        [$early, $moved] = $this->aDiscussion($category, authorId: $person->id, title: 'Unido antes');
        [$hidden] = $this->aDiscussion($category, title: 'Oculto');
        $writer = app(ForumWriter::class);
        $writer->mergeDiscussion($early->id(), $hidden->id(), new DateTimeImmutable('2026-11-12 10:00:00'));
        DB::table('forum_discussions')->where('id', $hidden->id()->value)->update(['is_hidden' => true]);
        $this->aLogEntry(['action' => 'discussion_hidden', 'discussion_id' => $hidden->id()->value, 'created_at' => '2026-11-12 11:00:00']);
        DB::table('users')->where('id', $person->id)->update(['anonymized_at' => '2026-11-13 10:00:00']);
        $writer->mergeDiscussion($visible->id(), $hidden->id(), new DateTimeImmutable('2026-11-14 10:00:00'));
        $this->assertSame([$person->id], $this->source()->accountsLeftBehind());

        $this->erase($person);

        $this->assertSame('', $this->row($moved)->plain_text);
        $this->assertSame('A la vista', $this->row($opening)->plain_text);
        $this->assertSame([], $this->source()->accountsLeftBehind());
    }

    public function test_a_very_long_name_is_still_found(): void
    {
        // Its pattern with every accent of every vowel is too large to compile
        $name = str_repeat('Ououououou', 10).' '.str_repeat('Ououououou', 10);
        $person = UserModel::factory()->create(['name' => $name, 'display_name' => null, 'email' => 'larga@example.test']);
        [, $post] = $this->aDiscussion($this->aCategory(), authorId: $person->id);
        $this->rewrite($post->id()->value, self::aBody("Soy {$name}.")->document, "Soy {$name}.");

        $this->erase($person);

        $this->assertSame('Soy [dato retirado].', $this->row($post)->plain_text);
    }

    public function test_a_name_of_ordinary_words_used_in_public_goes_only_as_it_is_written(): void
    {
        $person = UserModel::factory()->create(['name' => 'Buen Día', 'display_name' => 'Buen Día', 'email' => 'dia@example.test']);
        [, $post] = $this->aDiscussion($this->aCategory(), authorId: $person->id);
        $text = 'Que tengáis buen día. Firmado, Buen Día';
        $this->rewrite($post->id()->value, self::aBody($text)->document, $text);

        $this->erase($person);

        $this->assertSame('Que tengáis buen día. Firmado, [dato retirado]', $this->row($post)->plain_text);
    }

    public function test_an_address_that_names_the_person_goes_however_it_is_encoded(): void
    {
        [$person, , , , $opening] = $this->aPersonWithAPost('Hola');
        $link = static fn (string $href, string $text): array => ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]];
        $copy = 'forum/external/2026/11/0b6f1d7e-3c1a-4f0e-9a51-6f1e2d3c4b5a.webp';
        $this->rewrite($opening->id()->value, ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                $link('https://ejemplo.test/%E9?para=ana@example.test', 'uno'),
                $link('https://ejemplo.test/P%E9rez/caf%E9', ' dos'),
                $link('https://ejemplo.test/?q=Ana%20P%E9rez', ' tres'),
                $link('mailto:ana%40example.test', ' cuatro'),
            ]],
            ['type' => 'image', 'attrs' => ['origin' => 'external', 'src' => 'https://ejemplo.test/ana%40example.test.png?u=ana@example.test', 'path' => $copy, 'alt' => 'Foto']],
            ['type' => 'image', 'attrs' => ['origin' => 'external', 'src' => 'https://ejemplo.test/mesa.png', 'path' => $copy, 'alt' => 'Mesa']],
        ]], 'uno dos tres cuatro');

        $this->erase($person);

        $body = (string) $this->row($opening)->body;
        $stored = json_decode($body, true);
        $links = array_filter($stored['content'][0]['content'], static fn (array $node): bool => isset($node['marks']));
        $this->assertSame([' dos'], array_column(array_values($links), 'text'));
        $this->assertStringNotContainsString('example.test"', $body);
        $this->assertSame(['paragraph', 'paragraph', 'image'], array_column($stored['content'], 'type'));
        $this->assertSame('uno dos tres cuatro', implode('', array_column($stored['content'][0]['content'], 'text')));
    }

    public function test_the_images_of_what_goes_are_let_go_and_the_ones_readers_see_stay(): void
    {
        $files = new RecordingFileReleaser;
        $this->app->instance(MediaFileReleaserInterface::class, $files);
        [$person, , , $discussion, $opening] = $this->aPersonWithAPost('Hola');
        $hidden = $this->aPostOf($person->id, $discussion, 'Oculto');
        $this->rewrite($opening->id()->value, $this->anImage('a'), '');
        $this->rewrite($hidden->id()->value, $this->anImage('b'), '');
        DB::table('forum_posts')->where('id', $hidden->id()->value)->update(['status' => 'hidden']);
        $this->aRevision($opening->id()->value, $this->anImage('c'), '', $person->id);

        $this->erase($person);

        $this->assertEqualsCanonicalizing([$this->path('b'), $this->path('c')], $files->released);
        $this->assertStringContainsString($this->path('a'), (string) json_encode(json_decode((string) $this->row($opening)->body), JSON_UNESCAPED_SLASHES));
    }

    public function test_the_copy_holds_what_the_person_wrote_whatever_its_state_and_nobody_elses_words_or_names(): void
    {
        [$person, $subject, , $discussion, $opening] = $this->aPersonWithAPost('Hola');
        $other = UserModel::factory()->create(['display_name' => 'Luisito']);
        $theirs = $this->aReply($discussion, '2026-11-10 19:00:00', text: 'Palabras de Luis');
        $mine = $this->aPostOf($person->id, $discussion, 'x');
        $this->rewrite($mine->id()->value, ['type' => 'doc', 'content' => [
            ['type' => 'postQuote', 'attrs' => ['postId' => $theirs->id()->value], 'content' => self::aBody('Palabras de Luis')->document['content']],
            ['type' => 'postQuote', 'attrs' => ['postId' => $opening->id()->value], 'content' => self::aBody('Hola')->document['content']],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'De acuerdo con '], ['type' => 'mention', 'attrs' => ['id' => $other->id]]]],
        ]], 'x');
        $hidden = $this->aPostOf($person->id, $discussion, 'Oculto por algo');
        DB::table('forum_posts')->where('id', $hidden->id()->value)->update(['status' => 'hidden', 'hidden_reason' => 'Fuera de lugar']);
        $this->aPostOf($person->id, $discussion, 'Esperando', pending: true);
        // Its first version is the person's; moderation wrote the second, and the third is the current one
        $this->aRevision($opening->id()->value, self::aBody('Primera versión')->document, 'Primera versión', $other->id, 1);
        $this->aRevision($opening->id()->value, self::aBody('Escrito por la moderación')->document, 'Escrito por la moderación', $person->id, 2);

        $export = $this->personalDataSource()->exportFor($subject);
        $all = (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE);

        $this->assertSame("[cita de otra persona]\n> Hola\nDe acuerdo con [persona mencionada]", $export->data['posts'][1]['text'] ?? null);
        foreach (['Oculto por algo', 'Fuera de lugar', 'Esperando', 'Primera versión', 'Sesión del viernes'] as $own) {
            $this->assertStringContainsString($own, $all);
        }
        foreach (['Palabras de Luis', 'Luisito', $other->id, 'Escrito por la moderación'] as $others) {
            $this->assertStringNotContainsString($others, $all);
        }
        $this->assertTrue($export->data['posts'][0]['edited_by_moderation']);
        $this->assertCount(4, $export->data['posts']);
    }

    public function test_a_discussion_the_person_may_not_read_any_more_goes_by_its_number_unless_they_named_it(): void
    {
        [$person, $subject, $category] = $this->aPersonWithAPost('Hola');
        [$theirs] = $this->aDiscussion($category, title: 'Lo que tramamos');
        $this->aPostOf($person->id, $theirs, 'Yo también');
        DB::table('forum_discussions')->update(['is_hidden' => true]);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame(['Sesión del viernes', null], array_column($export->data['posts'], 'discussion_title'));
        $this->assertStringNotContainsString('Lo que tramamos', (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE));

        DB::table('forum_discussions')->where('author_id', $person->id)->update(['title' => 'Título de la moderación', 'title_by_moderation' => true]);
        $this->assertSame([null, null], array_column($this->personalDataSource()->exportFor($subject)->data['posts'], 'discussion_title'));
    }

    public function test_the_title_moderation_gave_to_a_discussion_split_off_is_not_the_persons(): void
    {
        [$person, $subject, $category] = $this->aPersonWithAPost('Hola');
        [$theirs] = $this->aDiscussion($category, title: 'Charla');
        $this->aPostOf($person->id, $theirs, 'Un aparte');

        // The person's post opens the new discussion, so they are its author, but they did not name it
        $split = app(ForumWriter::class)->splitDiscussion($theirs->id(), [2], $category->id(), new DiscussionTitle('Asunto reservado'), new DateTimeImmutable)->discussion;
        $this->assertSame($person->id, $split->authorId());
        $this->assertSame(['Sesión del viernes', 'Asunto reservado'], array_column($this->personalDataSource()->exportFor($subject)->data['posts'], 'discussion_title'));

        DB::table('forum_discussions')->update(['is_hidden' => true]);
        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame(['Sesión del viernes', null], array_column($export->data['posts'], 'discussion_title'));
        $this->assertStringNotContainsString('Asunto reservado', (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE));
    }

    public function test_the_dice_the_person_threw_in_secret_are_told_to_them_alone(): void
    {
        [$person, $subject, , $discussion] = $this->aPersonWithAPost('Hola');
        $body = new PostBody(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'roll', 'attrs' => ['expression' => '2d6+40', 'reason' => 'Sigilo', 'hidden' => true]]]]]], '');
        app(ForumWriter::class)->reply($discussion->id(), PostId::generate(), $person->id, $body, new DateTimeImmutable, needsApproval: false);

        $export = $this->personalDataSource()->exportFor($subject);

        $total = '= '.DB::table('forum_dice_rolls')->value('total');
        $this->assertStringContainsString($total, (string) $export->data['posts'][1]['text']);
        $this->assertStringNotContainsString($total, (string) DB::table('forum_posts')->where('discussion_id', $discussion->id()->value)->where('number', 2)->value('plain_text'));
    }

    private function ana(): UserModel
    {
        return UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => 'Anita', 'email' => 'ana@example.test', 'email_verified_at' => now()]);
    }

    /**
     * @return array{UserModel, PersonalDataSubject, Category, Discussion, Post}
     */
    private function aPersonWithAPost(string $text): array
    {
        $person = $this->ana();
        $category = $this->aCategory();
        [$discussion, $opening] = $this->aDiscussion($category, authorId: $person->id);
        $this->rewrite($opening->id()->value, self::aBody($text)->document, $text);

        return [$person, PersonalDataSubject::forAccount($person->id, $person->email), $category, $discussion, $opening];
    }

    private function source(): PostsPersonalDataSource
    {
        return $this->app->make(PostsPersonalDataSource::class);
    }

    private function aPostOf(string $userId, Discussion $discussion, string $text, bool $pending = false): Post
    {
        static $minute = 0;
        $minute++;

        return app(ForumWriter::class)->reply($discussion->id(), PostId::generate(), $userId, self::aBody($text), new DateTimeImmutable("2026-11-10 22:00:00 +{$minute} minutes"), $pending);
    }

    private function aQuoteOf(Post $post, Discussion $discussion, string $text): Post
    {
        $body = new PostBody(['type' => 'doc', 'content' => [['type' => 'postQuote', 'attrs' => ['postId' => $post->id()->value], 'content' => self::aBody($text)->document['content']]]], "> {$text}");

        return app(ForumWriter::class)->reply($discussion->id(), PostId::generate(), null, $body, new DateTimeImmutable, needsApproval: false);
    }

    private function erase(UserModel $person): void
    {
        DB::transaction(fn () => $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount($person->id, $person->email)));
    }

    private function row(Post $post): stdClass
    {
        return DB::table('forum_posts')->where('id', $post->id()->value)->sole();
    }

    /**
     * @return array<string, mixed>
     */
    private function counters(Discussion $discussion): array
    {
        return [
            ...(array) DB::table('forum_discussions')->where('id', $discussion->id()->value)->first(['post_count', 'last_post_id', 'last_activity_at']),
            ...(array) DB::table('forum_categories')->where('id', $discussion->categoryId()->value)->first(['discussion_count', 'post_count as category_posts']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function anImage(string $letter): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['origin' => 'upload', 'src' => $this->path($letter), 'path' => null, 'alt' => null]]]];
    }

    private function path(string $letter): string
    {
        return 'forum/posts/2026/11/'.str_repeat($letter, 8).'-3c1a-4f0e-9a51-6f1e2d3c4b5a.webp';
    }
}
