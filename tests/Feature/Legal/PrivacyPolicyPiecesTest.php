<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Application\DTOs\PostWriterDTO;
use Modules\Forum\Application\Services\CharacterWriterNames;
use Modules\Forum\Application\Services\DeletedPostPurger;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Infrastructure\PersonalData\ActivityPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\ModerationPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\ReportsPersonalDataSource;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;

/**
 * What the privacy policy says of the forum (forum#223), against what the module does.
 */
final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    use BuildsCharacters;
    use SeedsPersonalData;

    protected ?string $moduleName = 'forum';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('forum', $policy->ownTextModules);
        $this->assertNotContains('forum', $policy->reserveModules);
        $this->assertNotContains('forum', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['<h3>Foro</h3>', '<h3>Moderación del foro</h3>', '<strong>Registro de la moderación del foro:</strong>', 'Quien modera una categoría del foro, que además ve en ella'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    public function test_what_the_author_deletes_waits_the_days_the_policy_says(): void
    {
        $this->assertStringContainsString('Los mensajes que usted borra en el foro se vacían a los '.DeletedPostPurger::RETENTION_DAYS.' días.', $this->policyPieces()->uses[0]->retention);
    }

    /**
     * Only what takes something away is told: the policy never promises a notice of every decision
     */
    public function test_the_policy_promises_a_notice_only_of_what_is_told(): void
    {
        $said = $this->policyPieces()->uses[1]->data;
        $this->assertStringContainsString('Le avisamos, con el motivo, si le suspendemos o si ocultamos, borramos, rechazamos o vaciamos algo suyo. Si quitamos un tema entero, avisamos a quienes escribieron en él, pero el motivo solo lo recibe quien lo abrió. De otras decisiones, como editar un mensaje, cambiar el título de un tema, cerrarlo o moverlo, no le avisamos.', $said);

        $told = array_filter(ModerationAction::cases(), static fn (ModerationAction $action): bool => $action->takesAway());
        $this->assertEqualsCanonicalizing(['discussion_hidden', 'discussion_deleted', 'post_hidden', 'post_rejected', 'post_emptied'], array_column($told, 'value'));
    }

    /**
     * What others read stays without the name, and what nobody read any more is emptied
     */
    public function test_an_erased_account_leaves_what_the_policy_says(): void
    {
        $said = $this->policyPieces()->uses[0]->retention;
        $this->assertStringContainsString('se borran sus "me gusta", lo que sigue, hasta dónde ha leído y sus preferencias', $said);
        $this->assertStringContainsString('se vacía lo que ya no se veía, como los mensajes borrados u ocultos y las versiones anteriores', $said);
        $this->assertStringContainsString('Lo que leen otras personas se conserva sin su nombre', $said);

        $id = (string) $this->anAccount()->id;
        [$discussion, $opening] = $this->aDiscussion($this->aCategory(), authorId: $id);
        $post = $opening->id()->value;
        $this->aRevision($post, self::aBody('Antes decía otra cosa')->document, 'Antes decía otra cosa', $id);
        $hidden = $this->aReply($discussion, '2026-11-10 19:00:00', text: 'Texto oculto')->id()->value;
        DB::table('forum_posts')->where('id', $hidden)->update(['author_id' => $id, 'status' => 'hidden']);
        DB::table('forum_post_likes')->insert(['post_id' => $this->aReply($discussion, '2026-11-10 20:00:00')->id()->value, 'user_id' => $id, 'created_at' => now()]);

        $this->erase($id, PostsPersonalDataSource::class, ActivityPersonalDataSource::class);

        $this->assertDatabaseHas('forum_posts', ['id' => $post, 'plain_text' => 'Primer mensaje']);
        $this->assertDatabaseMissing('forum_posts', ['id' => $hidden, 'plain_text' => 'Texto oculto']);
        $this->assertDatabaseMissing('forum_post_revisions', ['post_id' => $post]);
        $this->assertDatabaseMissing('forum_post_likes', ['user_id' => $id]);
    }

    /**
     * «se borran su título en el foro, a qué avisos… y las denuncias resueltas que hizo»
     */
    public function test_moderation_keeps_of_an_erased_account_what_the_policy_says(): void
    {
        $this->assertStringContainsString('Al anonimizar la cuenta se borran su título en el foro, de qué decisiones se le avisó y las denuncias que hizo y ya están resueltas. Las que siguen abiertas se quedan sin su nombre ni su comentario. De las suspensiones y de lo que se decidió sobre ella se quitan los motivos, y queda qué se hizo y cuándo, sin su nombre.', $this->policyPieces()->uses[1]->retention);

        $id = (string) $this->anAccount()->id;
        $at = '2026-11-11 10:00:00';
        DB::table('forum_member_titles')->insert(['user_id' => $id, 'title' => 'Cartógrafa', 'created_at' => $at, 'updated_at' => $at]);
        $entry = $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Insultos']);
        DB::table('forum_moderation_told')->insert(['entry_id' => $entry, 'user_id' => $id, 'created_at' => $at]);
        $open = $this->aReport($id, null);
        $solved = $this->aReport($id, 'no_action');

        $this->erase($id, ModerationPersonalDataSource::class, ReportsPersonalDataSource::class);

        $this->assertDatabaseMissing('forum_member_titles', ['user_id' => $id]);
        $this->assertDatabaseMissing('forum_moderation_told', ['user_id' => $id]);
        $this->assertDatabaseHas('forum_moderation_log', ['id' => $entry, 'action' => 'post_hidden', 'reason' => null]);
        $this->assertDatabaseHas('forum_reports', ['id' => $open, 'reporter_id' => null, 'note' => null]);
        $this->assertDatabaseMissing('forum_reports', ['id' => $solved]);
    }

    /**
     * «lleva los motivos que se escribieron para usted, y de los demás solo dice que los hay»
     */
    public function test_the_copy_holds_the_reasons_written_for_the_person_only(): void
    {
        $this->assertStringContainsString('La copia de sus datos lleva los motivos que se escribieron para usted, y de los demás solo dice que los hay.', $this->policyPieces()->uses[1]->data);

        $id = (string) $this->anAccount()->id;
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Lleva un teléfono', 'details' => json_encode([ModerationLogEntry::FOR_AUTHOR => true])]);
        $this->aLogEntry(['subject_user_id' => $id, 'reason' => 'Lo contó Luis', 'created_at' => '2026-11-12 10:00:00']);

        $about = $this->app->make(ModerationPersonalDataSource::class)->exportFor(PersonalDataSubject::forAccount($id))->data['about_you'];

        $this->assertSame([['Lleva un teléfono', true], [null, true]], array_map(static fn (array $entry): array => [$entry['reason'], $entry['has_reason']], $about));
    }

    /**
     * A character never hides who writes: a post shows both names
     */
    public function test_a_post_in_character_names_the_person_too(): void
    {
        $this->assertStringContainsString('Mientras no tenga nombre público, sale "'.__('forum::messages.no_public_name').'".', $this->policyPieces()->recipients[0]->text);
        $this->assertStringContainsString('Si escribe como un personaje suyo, ven el nombre del personaje y también su nombre público, si lo tiene.', $this->policyPieces()->recipients[0]->text);

        $writer = $this->anAccount();
        $writer->forceFill(['display_name' => 'Marta'])->save();
        $character = $this->aCharacterOf((string) $writer->id);

        $names = $this->app->make(CharacterWriterNames::class)->namesFor(['post' => new PostWriterDTO((string) $writer->id, $character->id()->value, false)], null);

        $this->assertSame('Marta', $names['post']->name);
    }

    /**
     * «no se lo decimos, tampoco en la copia de sus datos»
     */
    public function test_the_copy_never_says_that_somebody_reported_the_person(): void
    {
        $this->assertStringContainsString('Si alguien denuncia un mensaje suyo, no se lo decimos, tampoco en la copia de sus datos, para proteger a quien denuncia.', $this->policyPieces()->uses[1]->data);

        $author = (string) $this->anAccount()->id;
        $post = $this->aDiscussion($this->aCategory(), authorId: $author)[1]->id()->value;
        $this->aReport((string) $this->anAccount()->id, null, $post);

        $this->assertSame([], $this->app->make(ReportsPersonalDataSource::class)->exportFor(PersonalDataSubject::forAccount($author))->data);
    }

    /**
     * @param  class-string<PostsPersonalDataSource|ActivityPersonalDataSource|ModerationPersonalDataSource|ReportsPersonalDataSource>  ...$sources
     */
    private function erase(string $id, string ...$sources): void
    {
        foreach ($sources as $source) {
            $this->app->make($source)->eraseFor(PersonalDataSubject::forAccount($id));
        }
    }

    private function aReport(string $reporter, ?string $resolution, ?string $post = null): string
    {
        $id = (string) Str::uuid();
        DB::table('forum_reports')->insert([
            'id' => $id, 'post_id' => $post ?? $this->aPlaceOfOthers()->id()->value, 'reporter_id' => $reporter, 'reason' => 'spam', 'note' => 'Se repite',
            'resolution' => $resolution, 'resolved_at' => $resolution === null ? null : now(), 'created_at' => now(),
        ]);

        return $id;
    }
}
