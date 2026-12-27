<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about the forum (forum#223). In Spanish and written here, as the policy is
 * only put together in Spanish. It has no dependencies: the core also asks for it while the module is off.
 *
 * Not every decision of the moderation is told to somebody, and the text says so. Whoever changes what is
 * told, what is kept, who sees it or what an erasure leaves goes over these texts too.
 */
final class ForumPolicyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'forum.posts',
                title: 'Foro',
                data: 'Lo que usted escribe y publica en el foro, con sus versiones anteriores, sus imágenes y sus tiradas de dados, sus personajes (nombre, descripción y retrato), sus "me gusta", lo que sigue, hasta dónde ha leído y sus preferencias, para que pueda participar y hablar con otras personas del sitio.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'No. Si solo lee con la sesión iniciada, guardamos hasta dónde ha leído y lo que siga.',
                retention: 'Mientras exista la cuenta. Los mensajes que usted borra en el foro se vacían a los 30 días. Al anonimizar la cuenta se borran sus "me gusta", lo que sigue, hasta dónde ha leído y sus preferencias, y se vacía lo que ya no se veía, como los mensajes borrados u ocultos y las versiones anteriores. Lo que leen otras personas se conserva sin su nombre, para no dejar huecos en sus conversaciones, y de lo que usted escribió se quitan también su correo y su nombre completo, si los puso. Los personajes con mensajes conservan su nombre, salvo que sea el de usted, y pierden la descripción y el retrato. Los demás se borran.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'forum.moderation',
                title: 'Moderación del foro',
                data: 'Las denuncias del foro, con su motivo y una nota, las suspensiones, el título que la moderación le ponga junto a su nombre, las decisiones de la moderación sobre lo que usted escribe, con su motivo, y de cuáles se le avisó, para mantener la convivencia y poder revisar esas decisiones. Si modera, también lo que decide. Le avisamos, con el motivo, si le suspendemos o si ocultamos, borramos, rechazamos o vaciamos algo suyo. Si quitamos un tema entero, avisamos a quienes escribieron en él, pero el motivo solo lo recibe quien lo abrió. De otras decisiones, como editar un mensaje, cambiar el título de un tema, cerrarlo o moverlo, no le avisamos. La copia de sus datos lleva los motivos que se escribieron para usted, y de los demás solo dice que los hay. Si alguien denuncia un mensaje suyo, no se lo decimos, tampoco en la copia de sus datos, para proteger a quien denuncia.',
                legalBasis: 'Interés legítimo en la convivencia del sitio (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Solo si denuncia, si modera o si hay que moderar lo que hace.',
                retention: 'El registro de la moderación del foro, {{plazo_registros}}. Las denuncias cuentan desde que se resuelven y las suspensiones desde que terminan. No se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto. Al anonimizar la cuenta se borran su título en el foro, de qué decisiones se le avisó y las denuncias que hizo y ya están resueltas. Las que siguen abiertas se quedan sin su nombre ni su comentario. De las suspensiones y de lo que se decidió sobre ella se quitan los motivos, y queda qué se hizo y cuándo, sin su nombre.',
                order: 20,
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de la moderación del foro:</strong> {{plazo_registros}}. Las denuncias, desde que se resuelven, y las suspensiones, desde que terminan.'),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Quienes pueden entrar en cada categoría del foro, que en las abiertas es cualquier persona. Leen lo que usted publica en ella con su nombre público y ven a quién le ha gustado cada mensaje. Si publicó sin tener nombre público, sale "Participante sin nombre público". Si escribe como un personaje suyo, ven el nombre del personaje y también su nombre público, si lo tiene.', order: 1),
            new PolicyLineDTO('Quien modera una categoría del foro, que además ve en ella los mensajes ocultos o pendientes de aprobar, los borrados hasta que se vacían, las versiones anteriores, las tiradas ocultas y las denuncias, sin que le digamos quién las hizo. Quien lo modera entero entra también en los espacios privados y ve quién hizo cada denuncia.', order: 2),
            new PolicyLineDTO('Quien dirige una campaña, que en el espacio de esa campaña ve también las tiradas ocultas y quién ha escrito con los personajes comunes.', order: 3),
            new PolicyLineDTO('Los servicios de contenido incrustado en el foro (YouTube, Vimeo, Twitch, Reddit, X, Bluesky, Instagram o TikTok), solo si usted carga ese contenido o ha aceptado sus cookies. Reciben su dirección IP.', order: 4),
        ];
    }

    public function transfers(): array
    {
        return [
            new PolicyLineDTO('Los servicios de contenido incrustado en el foro también pueden tratar datos fuera del Espacio Económico Europeo. No los contrata la asociación y se rigen por sus propias políticas de privacidad.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Written, 'publicaciones'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'suspensiones del foro'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'mensajes o temas que quita la moderación del foro'),
            new PolicyListItemDTO(PolicyListSlot::Announced, 'se crea un tema del foro en una categoría que ella elija'),
        ];
    }
}
