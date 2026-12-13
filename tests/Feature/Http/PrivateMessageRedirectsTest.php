<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Http;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The forum's own private messages moved to the core (forum#177). Their old addresses, still in
 * mails sent before, answer 301 to the core's pages: the inbox for any conversation address and
 * the account settings' «Mensajes» tab for the blocks. They say nothing about the conversation
 * the address named, which no longer exists.
 */
final class PrivateMessageRedirectsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_every_conversation_address_answers_the_core_inbox(): void
    {
        $member = UserModel::factory()->create();

        foreach ([
            '/foro/conversaciones',
            '/foro/conversaciones/nueva?para=00000000-0000-4000-8000-000000000000',
            '/foro/conversaciones/11111111-1111-4111-8111-111111111111',
            '/foro/conversaciones/11111111-1111-4111-8111-111111111111/novedades?despues=3',
        ] as $address) {
            $this->get($address)->assertStatus(301)->assertRedirect('/mensajes');
            $this->actingAs($member)->get($address)->assertStatus(301)->assertRedirect('/mensajes');
        }
    }

    public function test_the_blocks_address_answers_the_messages_tab_of_the_account_settings(): void
    {
        $this->get('/foro/bloqueos')->assertStatus(301)->assertRedirect('/perfil?tab=mensajes');
    }

    public function test_they_redirect_even_while_the_forum_is_a_preview_nobody_else_sees(): void
    {
        config(['modules.settings.forum.access' => 'preview']);

        $this->get('/foro/conversaciones/11111111-1111-4111-8111-111111111111')->assertStatus(301)->assertRedirect('/mensajes');
        $this->get('/foro/bloqueos')->assertStatus(301)->assertRedirect('/perfil?tab=mensajes');
    }
}
