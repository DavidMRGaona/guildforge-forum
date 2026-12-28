# Foro

Módulo de GuildForge con el foro de la comunidad: categorías, temas y mensajes, con las mismas cuentas, roles y aspecto que la web.

> En construcción. El plan está en la épica #1. Esta versión trae el modelo de datos, los temas automáticos de las publicaciones, los espacios de campaña, las páginas públicas, los «me gusta», el seguimiento, los avisos, la moderación, las tiradas de dados, la búsqueda y los personajes.

## Qué hay

- **Mensajes privados**: son los del core (`/mensajes`). El foro solo enlaza a ellos y usa sus bloqueos para «Ignorar». Ver [Mensajes privados](#mensajes-privados).
- **Categorías, temas y mensajes** en las tablas `forum_categories`, `forum_discussions` y `forum_posts`.
- **Mensajes**: se guarda el documento del editor (JSON de TipTap, nunca HTML) y una copia en texto plano para la búsqueda y los resúmenes. Ver [Editor de mensajes](#editor-de-mensajes).
- **Historial de ediciones** en `forum_post_revisions`: cada edición guarda antes la versión que sustituye. Quien modera ve todas las versiones.
- **Estados del tema**: abierto o cerrado. Además, un tema puede estar fijado y oculto, de forma independiente (un tema de normas puede estar fijado y cerrado).
- **Estados del mensaje**: visible, oculto por moderación, pendiente de aprobación y borrado por su autor.
- **Numeración sin huecos**: cada mensaje tiene un número dentro de su tema desde que se puede leer (al publicarlo o al aprobarlo), y lo conserva aunque se oculte o se borre. Quien lee ve siempre 1, 2, 3… y, en lugar de los ocultos o borrados, un aviso.
  - Un mensaje pendiente no tiene número. Al aprobarlo, recibe el siguiente libre y cuenta como actividad nueva.
  - Solo se puede eliminar del todo un mensaje pendiente (rechazado o retirado).
- **Contadores** de cada tema y cada categoría: mensajes, último mensaje y última actividad. Se recalculan en la misma transacción que cada escritura, con la categoría y el tema bloqueados.
  - Un tema cuenta sus mensajes visibles.
  - Una categoría cuenta los temas no ocultos que tienen al menos un mensaje visible, y los mensajes de esos temas.

## Categorías

- **Dos niveles**: categorías y subcategorías, sin más profundidad. Los temas pueden ir en cualquiera de los dos niveles.
- **Quién ve y quién escribe**, por separado: cualquiera (solo para ver), con sesión, socios, los roles que se elijan, o la plantilla o la dirección de la publicación a la que pertenece la categoría (los espacios de campaña).
  - Las reglas guardan el id de cada rol: renombrar un rol no las cambia, y un rol borrado ya no deja entrar a nadie. Los roles inactivos no cuentan.
  - Ver una subcategoría exige ver también su categoría madre, y al guardar se rechaza una subcategoría que vería más gente que su madre.
  - Para escribir hace falta una cuenta que pueda ver la categoría y que no tenga pendiente verificar su email.
- **Moderación**: quien tiene `forum:forum.moderate` ve, escribe y modera en todas las categorías, también en los espacios privados, que lo avisan en su cabecera. Además, cada categoría puede tener sus propios roles moderadores o, en un espacio de campaña, su dirección. Quien modera una categoría modera también sus subcategorías y puede escribir en ellas.
- **Todo falla cerrado**: una regla ilegible, una madre que no existe o una plantilla que no se puede leer significan que no hay acceso. Lo decide un único servicio, `CategoryAccessPolicy`.
- **Categorías del sistema**: «Mesas», «Campañas» y «Eventos», con claves estables. Las usan los temas automáticos. Se pueden renombrar y cambiar de aspecto, pero no borrar. Cada una existe solo mientras algún módulo ofrece sus publicaciones (ver [Depende de otros módulos](#depende-de-otros-módulos)).
- **Etiquetas de sistema de juego** (`game-system.<uuid>`, de los temas de cada publicación): sirven para filtrar, nunca para dar acceso.
- **Instalación**: al habilitar el módulo se crean «General», «Partidas por foro» y las del sistema cuyas publicaciones ofrece algún módulo (sin game-tables, solo «Eventos»), todas legibles por cualquiera.

## Páginas públicas

| Ruta | Qué muestra |
|---|---|
| `/foro` | Las categorías que se pueden leer, con sus subcategorías, y los temas recientes de todas |
| `/foro/c/<categoría>` | Sus subcategorías y los temas de la categoría y de ellas, con los fijados primero |
| `/foro/t/<número>-<título>[/<mensaje>]` | La conversación, por páginas de números de mensaje (1-20, 21-40…) |
| `/foro/nuevo` | Abrir un tema (con sesión) |

- **Número del tema**: cada tema recibe al empezar un número correlativo (1, 2, 3…), que es lo que identifica la dirección. Si el resto de la dirección no coincide (el tema se renombró), redirige a la buena con un 301. Si dos temas se abren a la vez y les toca el mismo número, se vuelve a intentar con el siguiente.
- **Lo que no se puede ver da 404**, nunca 403: una categoría privada, un tema oculto (salvo para quien lo modera) o un tema que no existe.
- **Listas**: por última actividad, con paginación por cursor (`?desde=`) sobre la actividad y el id, así que la actividad nueva nunca repite ni salta temas entre páginas. Filtros «Sin leer» (`?sin-leer=1`) y «Siguiendo» (`?siguiendo=1`, los temas que la persona sigue), solo con sesión, y etiqueta de sistema de juego (`?etiqueta=`). En una categoría, los fijados salen aparte en la primera página.
- **Conversación**: un enlace a un mensaje abre su página y lo resalta. Sin número, se abre en el primer mensaje sin leer (en el último si ya está todo leído) y, para quien nunca lo abrió o no tiene sesión, en el primero. La dirección del navegador sigue al mensaje que se lee, sin añadir entradas al historial. La URL canónica es la del principio de cada página.
- **Desde la conversación**: responder, citar (el texto seleccionado o el mensaje entero, con enlace al original) y editar o borrar los mensajes propios, con el editor de abajo.
- **No leídos**, solo con sesión:
  - Por persona y tema se guarda el último número leído (`forum_discussion_reads`). La página informa de los mensajes que ha tenido en pantalla, así que la marca avanza al leer, nunca por adelantado, y nunca retrocede. Al responder o abrir un tema, la marca llega hasta el mensaje propio.
  - «Marcar todo como leído», en el foro y en cada categoría (con sus subcategorías), guarda la fecha por persona y categoría (`forum_category_reads`): lo publicado antes cuenta como leído. Marcar todo el foro escribe una fila por categoría, no por tema.
- **Abrir un tema**: título de 3 a 120 caracteres, una categoría donde la persona pueda escribir (nunca «Mesas», «Campañas» ni «Eventos», que llenan las publicaciones), hasta 5 etiquetas de las que ya hay en el foro y el primer mensaje. Quien modera la categoría puede abrirlo fijado o cerrado.
- **Avisos en los canales**: un tema nuevo lanza el evento del core `ForumDiscussionStarted` (una vez, tras guardarse) solo si un invitado puede leer su categoría, la categoría está marcada en *Categorías que se anuncian* de los ajustes (ninguna por defecto) y no es una categoría del sistema ni un espacio de publicación. Lleva el título, la dirección pública, un extracto del primer mensaje y como etiquetas el nombre de la categoría y las del tema; nada del autor. Justo antes de enviar, el módulo de canales pregunta si el tema se puede seguir anunciando (`DiscussionAnnouncedContentSource`, `forum.discussion`, core ≥ 3.121): no sale si se borró, se ocultó, se movió donde un invitado no lee o se ocultó su primer mensaje.
- **Menú**: al habilitar el módulo se añade «Foro» al menú principal, como enlace del módulo. Se mueve o se quita en *Sitio web → Navegación*.
- **SEO**: las páginas públicas llevan título, descripción y URL canónica; las de categorías o temas que un invitado no puede leer, y el formulario de abrir tema, llevan `noindex`. El foro no sale en el mapa del sitio.

## Temas automáticos

Cada partida suelta, campaña y evento publicados tiene su tema en el foro sin que nadie lo abra. Todo llega por el contrato de publicaciones del core (`PublicationSourceInterface`, eventos `PublicationChanged` y `PublicationRemoved`): el módulo no importa nada de otros módulos. Lo hace `PublicationDiscussionSync`.

- **Un tema por publicación**, con la clave estable `<tipo>:<id>` en `forum_subject_discussions`. Volver a publicar nunca abre otro. Va en la categoría del sistema de su tipo (`game-table` → «Mesas», `campaign` → «Campañas», `event` → «Eventos»), con las etiquetas de sus `topics` (el sistema de juego).
- **El primer mensaje** lo escribe la cuenta del sistema: el resumen en texto plano, la fecha, el sistema de juego y un enlace a la ficha. Si cambian, se reescribe (queda como edición) y, si cambia el título, se renombra el tema.
- **Solo lo que está por llegar**: una publicación cancelada o terminada que nunca tuvo tema no lo tiene.
- **Avisos** como respuestas de la cuenta del sistema: nueva fecha; plaza libre en una partida llena con las inscripciones abiertas; cierre de inscripciones; cancelación, que cierra el tema; reactivación; retirada o borrado, que cierran el tema; y vuelta a publicar, que lo reabre. El tema nunca se borra.
  - Se guarda lo último que se dijo de cada cosa (los hechos), en la misma transacción que el aviso. Por eso, aunque la publicación se guarde dos veces, el aviso sale una sola vez. La primera lectura solo toma nota.
  - El módulo solo reabre lo que cerró él: un tema que cerró la moderación sigue cerrado.
  - Un tema que borra la moderación no se vuelve a abrir.
- **En cola**: cada cambio encola `SyncPublicationDiscussionJob`, que relee la publicación al ejecutarse. Si la fuente falla, el job falla y se reintenta: nunca se toma por una retirada. Si el tipo se queda sin fuente (su módulo deshabilitado), no se toca nada: su categoría y sus temas se ocultan (ver [Depende de otros módulos](#depende-de-otros-módulos)). Publicar en la web nunca falla por el foro.
- **Cierre de inscripciones a su hora**: si la publicación dice cuándo se cierran, se encola una comprobación para ese momento (una sola vez por hora de cierre).
- **Reconciliación diaria** (`forum:sync-publications`, a las 04:40): crea las categorías del sistema que falten y tengan ya fuente, y comprueba lo que cada fuente da por publicado (`publishedIds()`) y lo que el foro sigue, para lo publicado antes de habilitar el módulo y lo que se pierda por el camino. Corre también al habilitar o actualizar cualquier módulo (`SyncPublicationsAfterModuleChangeJob`, en un proceso nuevo, porque el que habilita arrancó sin las fuentes nuevas).
- **Cuenta del sistema**: el bot `forum.publisher` del core, que lleva el nombre del sitio (`SiteBrandingServiceInterface::siteName()`, que sigue a cada cambio). El módulo lo declara con `registerBots()` y se crea al hacer falta (`ForumPublisherBot`, en `Infrastructure/Bots`).
  - Como con cualquier bot, no tiene roles ni perfil público, y tiene una contraseña que nadie conoce y una dirección que no recibe correo (una cuenta adoptada conserva su propia dirección `.invalid`), así que nadie puede entrar con ella. El core oculta los bots de toda consulta de cuentas, así que el panel nunca los ofrece y no se pueden anonimizar ni desactivar desde él.
  - Se reconoce solo por su id, que el foro mantiene igual que el ajuste `forum_system_account_id`, nunca por su dirección: una cuenta que alguien registre no se toma por ella. Una instalación que ya tenía la cuenta del sistema la adopta como bot conservando su id (`EloquentSystemAccount`, en la primera sincronización de publicaciones tras actualizar), así que sus mensajes siguen con el mismo autor; en una instalación nueva se crea el bot directamente. Si el core no acepta adoptarla, se crea el bot nuevo y se avisa en el registro.
  - Nunca recibe nada ni se puede mencionar: lo que avise a personas (menciones, seguimiento, «me gusta», citas, correo, resumen diario) la salta con `SystemAccountInterface::isSystemAccount()`.
  - Desinstalar el módulo con sus datos borra el ajuste, pero deja la cuenta del bot (el core la conserva): al reinstalar la encuentra de nuevo por su clave.
- **Conversación en las fichas**: las fichas que ponen la ranura `subject-discussion` del core (eventos, mesas sueltas y campañas) piden la conversación de su tema a `GET /foro/fichas/<tipo>/<id>` cuando ya están pintadas. El ajuste *Conversación en las fichas* (`subject_conversations`, un valor por tipo) decide cómo se ve: **No mostrar** (por defecto, también para un tipo que traiga un módulo más adelante o un valor que no se reconoce), **Solo lectura** (últimos mensajes y enlace al tema; sin editor, citas ni edición, y sin mensajes una línea «Todavía no hay mensajes · Comentar en el foro») o **Leer y responder**. Con «No mostrar» la ruta responde `{"conversation": null}`, igual que un tema que no existe. El panel solo ofrece los tipos con fuente activa; el valor de un tipo sin fuente se conserva al guardar.
- **Quién cerró el tema**: cada tema sabe si lo cerró el propio foro (`closed_by_system`). Cerrarlo o abrirlo a mano lo borra, así que el foro nunca abre lo que cerró la moderación.

## Espacios de campaña

Cada campaña tiene un espacio privado en el foro para su plantilla, donde jugar por escrito y organizarse. Lo hace `CampaignSpaceSync`, en el mismo job que el tema automático.

- **Una subcategoría privada por campaña** dentro de «Campañas», ligada a la campaña (`campaign.<id>`). Se crea cuando la campaña está publicada y en marcha, nunca para una que ya terminó o se canceló. La ven y escriben en ella la plantilla y la dirección, y la modera la dirección. El tema público de la campaña sigue en «Campañas». Su nombre sigue al título de la campaña.
- **Sin copia de la plantilla**: el acceso se pregunta al roster del core (`PublicationRosterInterface`) cada vez, así que entrar o salir de la campaña cambia el acceso al momento. Si el roster no responde, solo entra la moderación del foro.
- **Terminada o cancelada**: el espacio pasa a solo lectura. Su plantilla y su dirección lo siguen leyendo, y la dirección lo sigue moderando, pero solo escribe quien tiene `forum:forum.moderate`.
- **Retirada o borrada**: sin roster no hay plantilla, así que solo lo ve la moderación del foro (y queda en solo lectura). Al volver a publicarla, se recupera tal cual. Nunca se borran mensajes.
- **Solo lectura con origen** (`read_only_by` en `forum_categories`): la pone el foro (`system`) o la moderación (`moderation`, con el interruptor «Solo lectura» del panel).
  - El foro solo actúa cuando la campaña cambia (de en marcha a terminada, cancelada o retirada, o al revés), según lo último que vio (`space_open`). Entre medias manda la moderación.
  - Encender el interruptor hace la marca de la moderación: el foro ya no la quita al reactivar la campaña. Apagarlo la quita, aunque la pusiera el foro. Guardar sin tocarlo no cambia nada.
  - En una categoría en solo lectura (o con la madre en solo lectura) solo escribe quien tiene `forum:forum.moderate`, también en sus temas ocultos.
- **Cabecera**: la página de la categoría pinta `SpaceNotices.vue` (`resources/js/components/spaces`), que dice que la moderación puede entrar en un espacio privado y avisa cuando es de solo lectura (`isPublicationSpace` y `readOnly` de la cabecera; una madre en solo lectura cuenta).
- **Reconciliación diaria**: la de los temas automáticos comprueba también las campañas cuyo espacio aún admite mensajes.

## Depende de otros módulos

El foro nunca pregunta qué módulos hay ni importa nada de ellos: decide por los contratos del core. Una función que depende de un tipo de publicación existe solo mientras `PublicationSourceRegistryInterface::source(<tipo>)` lo encuentra, y la regla está en un único servicio, `PublicationAvailability`, que usan todas las partes (acceso, búsqueda, instalación, panel y fichas). Falla cerrado: si el registro falla, el tipo no está.

- **Sin la fuente**, lo que depende de ella se oculta para todos salvo quien tiene `forum:forum.moderate`, también para los moderadores de la propia categoría. No se borra nada ni hace falta migrar datos: un sitio que ya tiene «Mesas» y «Campañas» sin game-tables las deja ocultas al momento.
  - No sale en la lista de categorías ni de temas, las páginas dan 404, no se ofrece para abrir temas ni para moverlos (tampoco a la moderación) y no se indexa.
  - Búsqueda: `/foro/buscar` comprueba cada resultado contra las tablas, así que nunca lo enseña. En `/buscar` del core tampoco: las dos fuentes comprueban sus resultados al leerlos (`ChecksSearchHits`, core ≥ 3.58), aunque el índice aún tenga los documentos hasta que termina el `search:sync` que el core encola al deshabilitar el módulo.
  - Avisos, correo y seguimientos no entregan nada de lo oculto, y los temas seguidos no cuentan para la marca del menú.
  - En el panel, el recurso de categorías la sigue listando, con la insignia «Sin el módulo que la alimenta» (desde `2xl`, y en «Ver detalles») y un texto de ayuda bajo el nombre, para que quien administra pueda verla, editarla o borrarla. Nunca se ofrece como madre ni como destino al borrar (una subcategoría oculta conserva su madre al guardarla). Los ajustes no la ofrecen para anunciar. La página de moderación sigue mostrando sus denuncias y pendientes, porque solo la abre la moderación del foro.
  - Los avisos que ya estaban en cola se vuelven a comprobar al entregarse, así que tampoco llegan.
  - La moderación del foro la sigue viendo, con un aviso en la cabecera («Solo la moderación del foro ve esta categoría…»), y puede responder, cerrar o sacar temas de ella.
- **Al volver la fuente**, todo se ve otra vez tal cual. Si la categoría no existía (el foro se habilitó antes), se crea al habilitar el módulo, en la reconciliación diaria o en cuanto una publicación la necesita.

| Función | Qué contrato lee | Sin el módulo |
|---|---|---|
| Temas automáticos de partidas y campañas | Fuentes `game-table` y `campaign` (game-tables) | No hay «Mesas» ni «Campañas»; si ya existían, se ocultan con sus temas |
| Temas automáticos de eventos | Fuente `event` (del core) | Siempre está |
| Espacios de campaña | Fuente `campaign` con roster (`PublicationRosterInterface`) | Se ocultan con «Campañas»; sin roster solo entra la moderación del foro |
| Etiquetas de sistema de juego | `topics` de las publicaciones | No llegan etiquetas nuevas; las de los temas ocultos no salen en los filtros |
| Conversación en las fichas | Ranura `subject-discussion` y la fuente del tipo | Solo la pintan las páginas que existen; sin fuente, `/foro/fichas/<tipo>/<id>` no devuelve nada y el ajuste del tipo no se ofrece |
| Incrustaciones (#21) | Los servicios, ninguno: su lista es del foro. El consentimiento, `hasCookieConsent()` (cookie-consent) | Se incrustan igual; sin el módulo de cookies, cada reproductor pide un clic antes de cargarse |
| Anuncio de temas nuevos | Evento `ForumDiscussionStarted` (lo escucha channel-notifications) | El evento se lanza igual y nadie lo atiende |

Las funciones propias del foro (dados, personajes, apartes fuera de personaje, menciones, «me gusta») no dependen de ningún módulo. La única pieza que sí: en el espacio de una campaña, la dirección ve y revela las tiradas ocultas por el roster de la fuente de campañas; sin ella, las tiradas ocultas siguen funcionando con quien tira y la moderación.

## Me gusta, seguimiento y avisos

- **Me gusta**: uno por persona y mensaje (`forum_post_likes`), que se quita con otro clic. Lo da cualquiera con sesión que pueda leer el mensaje, también en temas cerrados o espacios de solo lectura, salvo su autor, y nunca en los mensajes de la cuenta del sistema, en temas ocultos ni en mensajes pendientes de aprobación. Cada mensaje enseña el número y, al pasar el ratón o tocarlo, los nombres de los 10 últimos.
- **Seguir un tema**: «Seguir» (cada respuesta), «Normal» (menciones y citas) o «Silenciar» (nada).
  - Se guarda en `forum_discussion_follows`. «Silenciar» es el silencio del core del tema (`MailSubjectMuteServiceInterface`, tipo `forum.discussion`), el mismo que ofrece el pie de cada correo, así que el foro, el correo y la pestaña «Avisos» de Ajustes de la cuenta siempre coinciden.
  - Abrir un tema o responder en él lo sigue, salvo que la persona lo haya quitado en la pestaña «Foro» de Ajustes de la cuenta (`forum_user_preferences`) o ya hubiera elegido algo para ese tema: una elección explícita no se pisa.
- **Seguir una categoría** (`forum_category_follows`, botón en su página): avisa de cada tema nuevo en ella y en sus subcategorías. Al entrar en la plantilla de una campaña se sigue su espacio y llega el aviso «Te han añadido a la campaña X», una sola vez; al salir se deja de seguir, salvo que la persona lo siguiera por su cuenta. Lo hace `SpaceRosterFollows`, que relee el roster al ejecutarse.
- **Avisos**, en la campana del core y por correo, con siete categorías en la sección «Foro» de la pestaña «Avisos»:

| Categoría | Qué avisa | Correo |
|---|---|---|
| `forum.replies` | Respuestas en temas que sigues (en la web, agrupadas por tema mientras no se lean) | Uno por tema hasta que se vuelve a leer; admite el resumen diario (la línea lleva a quien escribió: si esa cuenta se anonimiza, el core la borra y el foro la vuelve a escribir sin su nombre si aún no había salido) |
| `forum.discussions` | Temas nuevos en categorías que sigues y espacios de campaña en los que puedes entrar | Admite el resumen diario, con la línea ligada a quien abrió el tema (el aviso del espacio va solo en la web) |
| `forum.mentions` | Menciones y citas de un mensaje tuyo | Al momento |
| `forum.likes` | «Me gusta» de tus mensajes (agrupados por mensaje) | Nunca: solo en la web |
| `forum.approvals` | La moderación ha aprobado un mensaje o un tema tuyo que esperaba revisión (`ForumPostApproved`) | Al momento |
| `forum.suspensions` | Te han suspendido en el foro, con el motivo y la fecha de fin o «hasta que se levante» (`ForumUserSuspended`), y que se ha levantado (`ForumUserSuspensionLifted`, solo si seguía en vigor y no hay otra). También que la moderación ha ocultado, borrado o rechazado algo suyo, con el motivo, o un tema en el que había escrito, sin él, o que vuelve a verse (`ForumContentModerated`). Obligatoria | Siempre, al momento |
| `forum.reports` | Para quien modera: han denunciado un mensaje (`ForumPostReported`). En la web se agrupan por mensaje mientras haya denuncias abiertas | Solo por la primera denuncia abierta de cada mensaje |

- Cada persona recibe un solo aviso por mensaje: mención antes que cita y cita antes que seguimiento. Al editar un mensaje, solo avisa a quien menciona o cita por primera vez.
- Todo pasa por la cola: `ForumWriter` entrega cada mensaje que recibe número (respuestas, temas nuevos, aprobaciones y los mensajes de la cuenta del sistema) a `DeliverPostNoticesJob`, que decide a quién avisar (`PostNoticePlanner`), y cada aviso vuelve a comprobar al entregarse (`PostNoticeContext`) que la persona puede leer el tema en ese momento (`ForumAccessInterface`), que el mensaje sigue visible y que la cuenta está activa.
- Nunca se avisa a quien escribió el mensaje, a cuentas desactivadas o anonimizadas, ni a la cuenta del sistema.
- Los avisos tratan del tema (los de temas nuevos y espacios, de la categoría), así que silenciarlo desde el correo los calla también en la web. Al borrar un tema o una categoría se llama a `forgetSubject()`, que borra sus silencios y sus avisos.
- **Un mensaje que deja de verse se lleva sus avisos** (forum#197), porque enseñan un extracto. Cada aviso y cada línea del resumen declaran su mensaje (`forum.post-excerpt:<id>`, `PostNoticeDTO::EXCERPT`), y `ForumNoticesInterface::forgetPosts()` los borra a todas las personas.
  - Lo llama `ForumWriter`, en la misma transacción, cuando un mensaje se oculta, lo borra su autor, se purga o se vacía, y con todos los mensajes de un tema que se oculta, se borra o se une a uno oculto. Si no se pueden borrar los avisos, tampoco se retira el mensaje.
  - Un grupo de la campana desaparece entero aunque lleve otros mensajes. Al volver a mostrar el mensaje, sus avisos no vuelven.
  - El resumen diario guarda una sola línea por tema hasta que se vuelve a leer. Si la línea que se borra era esa, `ReopenDigestLinesJob` suelta la reserva (`mailed_through`) y la línea pasa a la siguiente respuesta visible que la persona no haya leído, o a la próxima que se publique. Solo para quien recibe las respuestas en el resumen y mientras esa línea no haya salido, es decir, si se guardó después de la última hora de envío (`MailDigestServiceInterface::time()`). Lo que ya llegó, al momento o en un resumen, no se repite, y una respuesta antigua nunca sale como nueva.
    - Soltar la reserva y guardar la línea nueva van en una transacción, así que un reintento vuelve a encontrar a la persona.
    - `digest_line_at` dice cuándo se guardó la línea, y está vacío si el correo salió al momento. Con esa fecha nadie recibe dos veces la misma: ni en un reintento, ni con dos borrados seguidos, ni quien ya tuvo la respuesta al momento y eligió el resumen después.
    - La línea se pierde, y la persona no recibe líneas de ese tema hasta que lo lea, en estos casos:
      - La cola falla tras confirmarse la retirada, al encolar el trabajo o en sus tres intentos.
      - La línea la guardó una versión anterior, que no apuntaba la fecha (solo el día en que se actualiza el módulo).
      - La respuesta se entrega justo mientras se borra la cuenta de alguien a quien su línea nombra: el core descarta la línea y la reserva ya está tomada. No se guarda ningún dato.
      - Se borra la cuenta de quien abrió el tema, el título la nombraba al guardar la línea y ese mismo día se le había cambiado.
      - El mensaje se retira cuando ya es la hora de envío y el resumen todavía no ha salido (el core lo lanza a y cinco) o se quedó para la siguiente pasada por el cupo de correo.
    - Si se borra la cuenta que escribió la respuesta de esa línea, el core quita la línea y el mismo trabajo la vuelve a escribir con el nombre anónimo.
  - Al autor se le quedan los avisos de lo que la moderación ocultó, borró o volvió a mostrar, con su motivo: declaran `forum.post`, que solo se olvida al vaciar el mensaje. «Tu mensaje se ha publicado» sí desaparece, porque lleva extracto.
  - No llega a los avisos guardados por versiones anteriores, que no declaran el mensaje, ni a uno que se guarde mientras se está retirando, desde que se olvidan sus avisos hasta que se confirma la operación: un momento al ocultar un mensaje, y lo que dure el borrado cuando se borran los datos de una persona. Si el mensaje lo borró su autor, ese último se va con la purga de los 30 días. Si lo ocultó la moderación, no lo recoge nada. Los que quedan duran lo que diga el core: 90 días si se leyeron y 180 si no.
- **A quién nombra un aviso** (forum#198): el extracto puede mencionar a otras personas, así que el aviso de la campana declara la cuenta de cada una (`PostNoticeDTO::namedPeople()`). Si una borra sus datos, el core borra los avisos que la mencionan, y con ellos su grupo entero.
  - Se declaran todas las menciones del mensaje, aunque caigan fuera del extracto, y las de los mensajes que cita, porque una cita copia los nombres como texto. El extracto no dice de quién es la cita, así que su autor solo se declara si el texto lo nombra. El nombre de un personaje tampoco, porque los mensajes también lo conservan, salvo que se llame como su dueño.
  - El extracto sale sin las citas (`WithoutQuotes`) cuando lo citado menciona a una cuenta ya borrada, cuando está borrado quien escribió una cita que va dentro de otra, o cuando no se puede saber a quién mencionaba: el mensaje citado ya no existe, está vaciado o se editó después de citarlo, o hay más de cinco citas unas dentro de otras.
  - La línea del resumen no lleva extracto, así que solo declara a quien escribió, el mensaje y el título del tema.
  - El extracto sale con los nombres de ahora (`PostRenderer::textsNow()`). Lo que escribió una cuenta ya borrada, o la menciona, se avisa con el nombre anónimo y sin declararla: con ella, el core descartaría el aviso.
  - `PostNoticeContext` pregunta qué cuentas están borradas antes de componer el aviso. Si el autor que nombra el aviso o alguien mencionado se borra después, sigue declarado y el core no guarda el aviso.
  - **Quien se nombra a sí mismo** (forum#202) también se declara: quien abrió el tema si el título lleva su nombre o su correo, quien escribe como personaje si el personaje se llama como él o el texto lo nombra, y el autor de lo que se cita, también dentro de otra cita, si el texto que se enseña lo nombra. Lo decide la misma búsqueda del borrado (`OwnNamesInterface`), así que su aviso se va con su cuenta aunque el tema o el personaje se llamen ya de otra forma, o el tema se haya unido a otro. Los textos se leen y después se pregunta, en una sola consulta, cómo se llaman las cuentas y cuáles están borradas. Si alguna lo está, los textos se leen otra vez y ya salen limpios. Si el borrado acaba más tarde, la cuenta queda declarada y el core no guarda el aviso.
  - Todos los avisos que enseñan el título de un tema, también los de las denuncias y los de las decisiones de la moderación, lo leen con `NoticeTitles` (o, los de un mensaje, con `PostNoticeContext`) y lo declaran (`forum.discussion-title:<id>`, `PostNoticeDTO::TITLE`). Cuando un borrado quita el nombre de la persona de un título, `forgetTitles()` borra los avisos que lo llevaban, aunque sean de respuestas de otras personas (forum#231).
  - No cubre los nombres que otras personas escriben a mano, sin mención, los nombres que tuvo antes la propia cuenta, ni los avisos guardados por versiones anteriores.
- El nombre que tiene ahora una categoría silenciada lo da `CategoryMailSubjectTitleSource` (core#1229), solo a quien puede leerla. El de un tema lo da su fuente de actividad.
- Los nombres que van al correo pasan por `EscapesMarkdown`.
- **Avisos de moderación** (`NotifyPostAuthorOfApproval`, `NotifyUserOfSuspension`, `NotifyAuthorsOfModeration` y `NotifyModeratorsOfReport`, oyentes en cola de los eventos de la moderación):
  - La aprobación avisa al autor desde el evento. A los seguidores, menciones y citas los avisa `ForumWriter::approvePost()` y el planificador nunca incluye al autor, así que nadie recibe dos avisos.
  - Las denuncias llegan a quien modera el mensaje: `CategoryModeratorFinder` reúne a los candidatos (permiso del foro, roles moderadores y dirección de la plantilla, de la categoría y de la de arriba) y cada aviso vuelve a preguntar a `ForumAccessInterface::canModerate()` al entregarse, así que quien esté suspendido o haya perdido el rol no lo recibe. No dice quién denunció ni lo que escribió, y quien denunció no recibe el aviso de su propia denuncia. Una denuncia ya resuelta no se avisa.
  - La suspensión solo se cuenta mientras sigue vigente y es la última de esa persona.
  - **Lo que se quita, con su motivo** (`ModerationAnnouncer`, `ContentModeratedNotification`): ocultar, borrar, rechazar y vaciar avisan a quien lo escribió. Un tema entero avisa a quien lo abrió y a cada persona que había escrito en él, una vez. Volver a mostrar algo avisa a quien le llegó el aviso de ocultado, y a nadie más: `forum_moderation_told` guarda a quién le llegó cada decisión (solo ids, `RememberWhoWasTold`). Se envía en grupos de 100 (`DeliverModerationNoticesJob`), que esperan en la cola todos o ninguno. Un grupo se reintenta solo mientras no haya salido ningún aviso suyo. Si falla a medias, quienes faltan siguen en un trabajo aparte, para no dejar a nadie sin aviso ni avisar dos veces a los demás. En la cola van solo ids: `ModerationDecisions` lee el historial al entregar y no dice nada si la decisión ya se deshizo o hay otra más nueva, si el foro está en vista previa para esa persona o si su cuenta no está activa. Quien ya no ve la categoría no recibe el título.
    - No dice quién lo decidió, quién lo denunció ni lo que ponía el mensaje. Quien modera algo suyo no recibe aviso, y nada se anuncia mientras se impersona.
    - Solo se cuentan los motivos escritos para el autor: la fila del historial lleva `for_author` en `details`. Los de versiones anteriores se escribieron para el historial y no salen nunca, tampoco al volver a mostrar lo que se ocultó entonces.
    - El diálogo de ocultar o borrar un tema dice a cuántas personas se avisará (`ModerationAnnouncer::peopleToTell()`). Lo pide al abrirse (`forum.moderation.discussions.people`, solo para quien modera el tema y con su propio límite), nunca al cargar la página. Si no llega, el diálogo funciona igual sin el número.
    - **El motivo de un tema entero solo lo lee quien lo abrió.** `ModerationDecisions` no se lo da a nadie más, así que quien solo había escrito en él recibe otro texto (`*_with_yours` y `whole_discussion`), y su copia de datos solo dice que se le avisó.
    - Para pedir la revisión da el correo de «Datos de la asociación» de las páginas legales o, si falta, el de «Sobre nosotros». Sin ninguno, dice que se pida a la asociación.
    - En la campana el motivo se corta si es largo. En el correo va entero.
    - El aviso declara la cuenta de quien abrió el tema (si es de otra persona) y el mensaje (`forum.post:<id>`): se borra al borrar esa cuenta, y al vaciar el mensaje.

## Moderación

Modera un tema quien tiene `forum:forum.moderate` (todo el foro) o modera su categoría (sus roles moderadores o, en un espacio de campaña, la dirección). Todo pasa por `ForumModeration`: comprueba el permiso (lo que no se puede leer da 404 y lo que no se puede moderar, 403), escribe con los bloqueos de `ForumWriter` y anota la acción en el historial en la misma transacción.

- **En el tema** (menú «Moderar» de la cabecera): fijar y desfijar, cerrar y reabrir, renombrar, mover, separar mensajes, unir a otro tema, ocultar y mostrar, y borrar.
  - **Mover**: solo a una categoría que quien mueve también modere, nunca a «Mesas», «Campañas» ni «Eventos». El tema de una publicación no se mueve: se queda donde lo puso el foro.
  - **Separar mensajes** (`ForumModeration::split()`): la página pasa a modo selección, con una casilla en cada mensaje con número salvo el primero (la elección se recuerda entre páginas en esa pestaña, hasta 500). Un diálogo pide el título y la categoría del tema nuevo (la del tema o una a la que se pueda mover), un motivo y una casilla. Los mensajes se numeran desde 1 en el tema nuevo, en su orden, y conservan su estado, fechas, «me gusta», tiradas, personaje y denuncias. El tema nuevo lo empieza quien escribió el primero que lleva, con su fecha, copia las etiquetas, quién lo sigue y hasta dónde lo leyó cada cual, y no se anuncia ni vuelve a avisar a nadie.
  - **Unir a otro tema** (`ForumModeration::merge()`): el tema actual desaparece dentro del que se elige por número o dirección (el diálogo lo busca primero y pide una casilla). Sus mensajes se añaden después del último del destino, en orden de publicación; los pendientes siguen pendientes allí. Quien leyó todo el destino queda leído hasta donde leyó el unido; los seguimientos pasan al destino salvo que ya hubiera elegido algo en él. La última actividad del destino es la de su mensaje publicado más tarde.
  - **Nunca se renumera lo que ya existía**. El tema original conserva sus números, con la marca «N mensajes movidos a …» en su sitio (enlazada para quien puede leer el destino), y nunca vuelve a dar esos números. Las páginas son tramos fijos de números (1-20, 21-40…), así que una con huecos trae menos mensajes. `forum_post_redirects` guarda cada mensaje que salió de un tema con el número que tenía allí y apunta al mensaje (sigue sus movimientos posteriores); `forum_discussion_redirects` guarda cada tema unido con su número, que ningún otro toma. La dirección antigua de un mensaje o de un tema unido redirige con 301 a su sitio actual (`ForumRedirects`), también desde los avisos y los enlaces guardados; a quien no puede leer el destino no se le dice cuál es.
  - Solo quien modera las dos categorías (o el tema destino). Los temas de publicaciones y los que esperan aprobación no se separan ni se unen. Las dos acciones bloquean las categorías y después los temas, cada cosa en orden de id, y quedan en el historial (en el tema de origen, con el otro en los detalles).
  - **Borrar** es definitivo (el tema y todos sus mensajes): solo lo hace quien modera todo el foro, y pide marcar una casilla. Quien modera una categoría lo oculta.
  - Ocultar y borrar piden un motivo, que lee quien abrió el tema. A quienes escribieron en él se los avisa sin el motivo. Cerrar, mover, separar y unir admiten uno, que solo queda en el historial.
  - El motivo obligatorio lo comprueba `ForumModeration` (`ModerationAction::takesAway()`), así que vale igual para el foro, la cola de moderación y el panel. Sin él responde 422 con `reason_required`.
- **En cada mensaje** (menú «Moderar» de su pie): ocultar con un motivo (300 caracteres), que leen su autor y la moderación, y mostrar; aprobar o rechazar lo pendiente (rechazar borra el mensaje y pide un motivo, que lee su autor, y marcar una casilla). La moderación edita también los mensajes ajenos con el editor de siempre; la versión anterior queda en el historial del mensaje.
  - **Vaciar para siempre** (solo quien modera todo el foro, con un motivo que lee su autor y una casilla que comprueba también el servidor) es para los datos personales: borra en el momento el texto, las versiones anteriores y las tiradas, sin los 30 días de un mensaje borrado, y deja «Mensaje borrado». Sus imágenes dejan de verse y se sueltan. También se quita lo que suele repetirlo: los comentarios de sus denuncias, los motivos que hubiera en el historial sobre ese mensaje y los avisos que los contaban. El historial solo dice que se hizo y el motivo dado al vaciarlo, y el registro, quién y qué mensaje, por id. No se puede mientras se impersona, en ningún modo. El diálogo avisa de cuántos mensajes lo citan o le responden (`copyCount`, solo para quien puede vaciar: cuenta también los ocultos y los de temas que no lee, sin decir cuáles), porque una cita guarda su propia copia del texto. No cuenta las citas que solo quedan en versiones anteriores de otros mensajes.
  - Al editar un mensaje de una cuenta anonimizada, si cambió desde que se abrió el editor (`version`), guardar responde 409: un editor abierto antes devolvería lo que el borrado acaba de quitar. En los demás mensajes gana, como siempre, la última edición.
- **Lo que hace la moderación es suyo** y el foro nunca lo deshace:
  - un tema que cierra la moderación no lo reabre el foro (`closed_by_system` se borra al cerrarlo a mano);
  - un título que pone la moderación ya no sigue al de la publicación (`title_by_moderation`);
  - un primer mensaje de un tema automático que edita la moderación ya no se reescribe;
  - el foro decide sus cambios sobre el tema bloqueado (`ForumWriter::changeDiscussion()`), así que lo que haga la moderación a la vez no se pisa;
  - un espacio de campaña en solo lectura por la moderación sigue así (`read_only_by`).
- **Aprobación previa**, por categoría (*Aprobación previa* en el formulario, de 0 a 50; 0 la apaga): los mensajes de quien tenga menos mensajes publicados en todo el foro que ese número esperan a que la moderación los apruebe. Cuentan los mensajes a la vista y los que borró su autor, nunca los ocultos ni los pendientes. Quien modera la categoría y la cuenta del sistema nunca esperan. Si no se puede comprobar, el mensaje espera (falla cerrada).
  - Una respuesta pendiente no tiene número; al aprobarla recibe el siguiente libre.
  - Un tema cuyo primer mensaje espera, espera con él (`awaiting_approval`): solo lo ven su autor y la moderación, no sale en las listas, no admite respuestas y su menú solo ofrece aprobar o rechazar. Al aprobarlo se abre a sus lectores y, si toca, se anuncia en los canales una sola vez y tras guardarse (`DiscussionAnnouncer`, con las mismas reglas que al abrirlo). Rechazarlo borra el tema.
- **Límites**: *Mensajes por minuto* y *Temas por hora* por persona (5 por defecto, de 1 a 60), en los ajustes. Cada tema cuenta también como mensaje. Al pasarse se responde 429 con `Retry-After` y un mensaje que dice cuánto esperar.
- **Denuncias** (`forum_reports`): cualquiera con sesión denuncia un mensaje a la vista que no sea suyo, con un motivo de una lista cerrada (spam, ofensivo, fuera de tema, datos personales de otra persona, otro) y un comentario opcional. Mientras su denuncia sigue abierta, volver a denunciar no hace nada. Quien escribió el mensaje no sabe quién lo denunció.
  - Se resuelven todas las denuncias abiertas de un mensaje a la vez: «oculto» (oculta el mensaje, con el motivo), «editado» o «sin acción». Ocultar o editar un mensaje denunciado desde el tema también las resuelve.
  - Al denunciar se lanza `ForumPostReported` (tras guardarse), para que los avisos lleguen a la moderación.
- **Suspensiones** (`forum_suspensions`): quien modera todo el foro suspende a una persona unos días o sin fecha de fin, con un motivo que esa persona ve en el foro. Mientras dura, lee, pero no escribe, no denuncia y no modera nada; «me gusta» debe preguntarlo igual (`ForumSuspensions::isSuspended()`). Se levanta sola al terminar (no hace falta ninguna tarea) o antes, a mano.
  - Nadie se suspende a sí mismo ni a la cuenta del sistema, y a quien modera todo el foro solo lo suspende el rol `admin` (dos moderadores no pueden suspenderse entre sí). Nadie levanta su propia suspensión, y solo `admin` levanta la que puso `admin` (o alguien cuya cuenta ya no existe) o la de quien modera todo el foro. Quien está suspendido no modera nada, aunque modere todo el foro. Una suspensión nueva sustituye a la que estuviera en vigor.
  - Si no se pueden leer las suspensiones, nadie escribe (falla cerrada).
  - Al suspender se lanza `ForumUserSuspended` (tras guardarse), al levantarla a mano mientras seguía en vigor, `ForumUserSuspensionLifted` (una que termina sola no avisa), y al aprobar un mensaje, `ForumPostApproved`, para los avisos.
- **Página «Moderación»** del foro (`/foro/moderacion`, enlace en la portada y en cada tema para quien modera algo): las denuncias pendientes y lo que espera aprobación en las categorías que la persona modera, para resolverlo sin el panel. Quien no modera nada recibe 404.
- **Historial** (`forum_moderation_log`): quién hizo qué, a quién, dónde, cuándo y por qué. Solo se añaden filas: qué se hizo, cuándo y quién no cambia nunca, y cada una se borra pasado el plazo de los registros internos (ver abajo). Guarda el título y el número del tema, así que se lee aunque el tema ya no exista. Al anonimizar una cuenta, los títulos de sus temas dejan de nombrarla (los de temas ocultos o sin aprobar desaparecen) y las filas sobre ella se quedan con la acción, la fecha y quién la hizo, sin el motivo ni los demás textos sobre ella (en renombrados, títulos y personajes, los detalles dicen «Textos retirados al anonimizar la cuenta»).
- **Cuánto se guarda todo esto** (`forum:prune-moderation`, cada día a las 04:55): lo que dure el plazo *Registros internos de la administración* de «Privacidad» (`RetentionPeriodKey::InternalLogs`, 3 años por defecto), leído en cada pasada. Desactivado o ilegible, no borra nada. Solo borra `ModerationPruner`, en lotes:
  - El historial, por la fecha de cada fila. Se queda la última fila que ocultó un mensaje o un tema que sigue oculto, y la del último renombrado de un tema oculto. Sin ellas, `HiddenByModeration` tomaría por palabras de la persona lo que la moderación ocultó o escribió después de anonimizar su cuenta, y lo borraría. Si el tema de una de esas filas ya no existe, pierde el título, porque nada diría ya de quién era.
  - Las denuncias resueltas, desde que se resolvieron. Una abierta no se borra nunca.
  - Las suspensiones, desde que terminaron, solas o levantadas. Una en vigor no se borra nunca.
  - Lo cerrado, fijado, movido, unido o separado sigue igual y se puede deshacer: el foro lo sabe por el propio tema y por sus redirecciones, no por el historial.

### Endpoints de moderación (JSON, con sesión, 60 por minuto)

| Método y ruta | Qué hace |
|---|---|
| `POST /foro/temas/{tema}/moderacion` | `{"action": "pin" \| "unpin" \| "close" \| "reopen" \| "hide" \| "show" \| "rename" \| "move", "reason"?, "title"?, "from"?, "category"?}`. Al renombrar, `from` es el título con el que se abrió el formulario |
| `DELETE /foro/temas/{tema}` | Borrar el tema, con `{"confirmed": true, "reason"?}` |
| `POST /foro/mensajes/{mensaje}/moderacion` | `{"action": "hide" \| "show" \| "approve" \| "reject", "reason"?}`, o `{"action": "empty", "confirmed": true}` (403 al impersonar) |
| `POST /foro/mensajes/{mensaje}/denuncias` | Denunciar, con `{"reason", "note"?}` (10 por minuto) |
| `POST /foro/mensajes/{mensaje}/denuncias/resolver` | `{"resolution": "hidden" \| "edited" \| "no_action", "reason"?}` |
| `POST /foro/suspensiones` | Suspender, con `{"user", "reason", "days"?}` (sin `days`, sin fecha de fin) |
| `DELETE /foro/suspensiones/{suspensión}` | Levantar una suspensión, con `{"reason"?}` |

Algo que la moderación nunca hace (mover a una categoría del sistema, un título fuera de límites) responde 422 con `reason`; una acción sobre algo que ya está así (cerrar un tema cerrado), 409.

## Editor de mensajes

El editor es TipTap en el navegador. Lo que se envía y se guarda es su documento JSON, que el servidor comprueba contra un esquema propio antes de guardarlo. Si no encaja, responde 422 con un código (`reason`) y la ruta dentro del documento (`path`); nunca lo arregla a escondidas. Nunca se acepta HTML de quien escribe.

### Esquema

| Nodo | Contenido | Atributos |
|---|---|---|
| `doc` | bloques | ninguno |
| `paragraph` | texto e inline, con marcas | ninguno |
| `heading` | texto e inline, con marcas | `level`: 2, 3 o 4 (el 1 es el título del tema) |
| `blockquote` | bloques | ninguno |
| `postQuote` | bloques | `postId`: id del mensaje citado |
| `bulletList`, `orderedList` | `listItem` | `orderedList`: `start` opcional (1 a 100 000) |
| `listItem` | bloques | ninguno |
| `codeBlock` | texto sin marcas | `language` opcional (`[a-z0-9][a-z0-9+#.-]{0,29}`) |
| `horizontalRule`, `image` | — | `image`: `origin` (`upload` o `external`), `src`, `path` y `alt` opcional (300 caracteres). Una subida: `src` es su ruta en `forum/posts/` y `path` es nulo. Una imagen de otro sitio: `src` es su dirección https tal como la escribe el servidor y `path`, la copia del foro en `forum/external/` |
| `hardBreak`, `mention` (inline) | — | `mention`: `id` de la cuenta |
| `roll` | — | `expression` y `reason` (hasta 200 y 100 caracteres), `rollId` (id de la tirada, solo lo pone el servidor) y `hidden` (tirada oculta; solo cuenta en una tirada nueva); nunca un resultado |
| `ooc` | bloques | ninguno: aparte fuera de personaje |
| `embed` | — | `service` (clave de un servicio de la lista) e `id` (el que su proveedor lee de un enlace y comprueba). Nunca HTML ni direcciones |

Marcas: `bold`, `italic`, `strike`, `code` y `link` (solo `href`, a `http`, `https` o `mailto`, sin credenciales).

Límites (`DocumentLimits`): 256 KB de JSON, 16 niveles, 10 000 nodos, 65 000 caracteres de texto, 20 menciones, 10 citas, 10 tiradas y 5 incrustaciones por mensaje; las imágenes por mensaje, según los ajustes. Un mensaje sin texto, imagen, mención ni tirada está vacío.

- **Menciones y citas** guardan el id de la cuenta o del mensaje. El nombre y el enlace se buscan al pintar el mensaje, así que cambiar de nombre no rompe nada. Una cita guarda además, como texto, las palabras que copia del original (ver [Qué nombre se enseña](#qué-nombre-se-enseña)). Una cita muestra autor y enlace solo a quien puede leer el original, y al guardarla su texto tiene que estar en el mensaje citado (se comparan letras y cifras), para que nadie atribuya a otra persona lo que no dijo. Al editar, las citas que el mensaje ya tenía se quedan mientras digan lo mismo, aunque el mensaje citado se haya borrado, vaciado o cambiado (`KeptQuotations`): cambiarlas o repetirlas es citar de nuevo. Las menciones que ya tenía también se quedan, aunque la cuenta se haya borrado o ya no tenga nombre público, y no vuelven a avisar a nadie.
- **Imágenes**: las sube quien tiene `forum:posts.upload_images` a `POST /foro/imagenes`, con los formatos (de JPEG, PNG, WebP y GIF; nunca SVG), el peso, el lado máximo, las imágenes por mensaje y las subidas por hora de los ajustes. El tipo se lee de los bytes. Se guardan en `forum/posts/<año>/<mes>/`. La fuente de medios `forum.posts` las cuenta como usadas mientras alguna versión de un mensaje las muestre, también si el mensaje está oculto o borrado (hasta que se vacía). La biblioteca de medios solo enseña las de los mensajes que lee cualquier miembro y tapa las demás, también las que ya no usa nadie ([Biblioteca de medios](#biblioteca-de-medios)). Si el core rechaza la imagen porque no se puede leer o tiene demasiados píxeles (core#1096), la respuesta es un 422 (`image_refused`) con el motivo. Lo mismo pasa con las de otros sitios.
- **Imágenes de otros sitios**: las pone quien tiene `forum:posts.external_images`, desde los sitios de los ajustes (`imgur.com` por defecto; cada uno vale con sus subdominios y solo por https). El navegador nunca pide nada al otro sitio:
  - El editor pide la copia a `POST /foro/imagenes/externas` (`{"url": …}`, mismo límite por hora que las subidas): botón «Imagen de otro sitio», o pegar la dirección de un archivo de imagen de un sitio permitido. Responde la dirección, la copia y dónde verla.
  - El servidor la descarga una vez (`ExternalImageImporter`), la comprueba como una subida (imagen real por sus bytes, de un formato admitido, sin pasar el peso ni 8000 px) y la guarda reducida y sin metadatos en `forum/external/<año>/<mes>/`. La tabla `forum_external_images` dice de qué dirección es cada copia; la misma dirección se reutiliza.
  - Al publicar (`ExternalImageRules`), cada imagen nueva necesita el permiso, un sitio que siga en la lista y la copia de esa misma dirección; si no, 422 (`external_image_not_allowed`, `external_image_host`, `invalid_image`). Las que el mensaje ya tenía se conservan al editarlo, también como moderación, sin volver a comprobarlas.
  - Se pinta la copia con «Imagen de <sitio>» enlazando al original (`noreferrer`, `no-referrer`). Si la copia no se puede mostrar, queda el enlace. Si el original desaparece, la copia sigue.
  - **SSRF** (`Infrastructure\Fetching\GuardedRemoteFetcher`): solo https al puerto 443 y a nombres de host, nunca IP. Se resuelve el DNS (`DnsHostResolver`) y todas las direcciones tienen que ser públicas (`Domain\ValueObjects\IpAddress`: se permite, no se deniega; fuera quedan bucle local, privadas, de enlace local y de metadatos, CGNAT, ULA, multicast, documentación, NAT64, 6to4, Teredo y las IPv4 en IPv6). curl se fija a la dirección comprobada (`CURLOPT_RESOLVE`), y después de conectar tiene que haber hablado con ella. Sin proxy del entorno, sin cookies, sin compresión, TLS verificado, 3 s para conectar y 8 en total, y el peso cortado mientras llega. Redirecciones: 3 como mucho, solo al mismo host y comprobando cada salto. Lo que no se puede comprobar se rechaza.
- **Incrustaciones** (`embed`): publicaciones de Reddit, X, Bluesky, Instagram, TikTok, YouTube, Vimeo y Twitch.
  - La lista es cerrada (`Application\Embeds\EmbedProviders::builtIn()`): cada servicio es una clase `EmbedProviderInterface` que lee sus enlaces, comprueba el id y construye a partir de él la página, el oEmbed y el reproductor. Para añadir uno, una clase y una línea en `builtIn()`. Los ajustes encienden o apagan cada uno.
  - El editor pide a `POST /foro/incrustaciones` (`{"url": …}`, 30 cada 10 minutos, no para quien está suspendido) qué es el enlace: botón «Incrustar publicación» o, al pegar un enlace de un servicio activo, el aviso «¿Quieres incrustar la publicación?».
  - El servidor trae una vez el oEmbed con el mismo descargador protegido que las imágenes (`EmbedCards`) y guarda la tarjeta en `forum_embeds`: título, autor y la copia de la miniatura (solo de los hosts del servicio, en `forum/external/`). El HTML del oEmbed nunca se guarda ni se pinta: se lee para sacar el texto de X o Bluesky y el DID de Bluesky. Instagram y Twitch no dan oEmbed sin clave: su tarjeta es el servicio y el enlace. Si el servicio no da la publicación, la tarjeta queda con el enlace y se vuelve a probar un día después.
  - Quien lee ve la tarjeta del foro (textos escapados) con «Ver en <servicio>». El reproductor solo se carga con «Cargar contenido de <servicio>» o si ya aceptó la categoría de cookies del servicio (`hasCookieConsent()`, también si la acepta después); sin módulo de cookies, siempre hace falta el clic (`composables/useEmbeds.ts`). Va en un iframe con `referrerpolicy="no-referrer"` (YouTube, `strict-origin`: sin referente su reproductor no carga) y un `sandbox` con lo mínimo que necesita su servicio (`EmbedPlayer`): su script en su origen y sus enlaces en una pestaña nueva para todos, y enviar a una pantalla (`allow-presentation`) solo para YouTube y Vimeo. Ninguno recibe navegación de la página, formularios ni ventanas modales. El navegador vuelve a filtrar los tokens con la misma lista, y sin ninguno válido el sandbox queda vacío. Las publicaciones de Reddit, X, Bluesky e Instagram avisan de su altura y el marco la sigue (entre 80 y 2400 px); solo se atiende el aviso que llega de la ventana de ese mismo marco y desde su origen. Ningún script del servicio se ejecuta en la página.
  - Los orígenes de los reproductores de los servicios activos (`EmbedProviderInterface::frameOrigins()`) entran en el `frame-src` de la CSP del core (`ContentSecurityPolicySourcesInterface`, core 3.57; `Application\Services\EmbedFrameOrigins`). Se leen de los ajustes cada vez que se construye la cabecera: apagar un servicio lo saca de la política en la siguiente petición, y sin ninguno activo queda `frame-src 'self'`.
  - Al apagar un servicio, los mensajes que ya lo incrustan muestran la tarjeta sin el botón; no se puede añadir uno nuevo (`embed_disabled`).
- **Metadatos**: las subidas, las copias y los retratos de personajes se guardan sin EXIF (con su posición GPS), XMP, IPTC, comentarios ni textos (`Application\Images\ImageMetadataStripper`, que trabaja sobre la estructura del archivo y conserva perfiles de color y animaciones). Un JPEG girado por su EXIF se endereza antes. Lo que no se puede leer entero se rechaza.
- **Tiradas** (`roll`): el editor guarda la expresión y el motivo, nunca el resultado. El servidor tira los dados al publicar (`random_int`, a través de `Domain\Dice\NumberGenerator`) y guarda la tirada aparte, en `forum_dice_rolls` (mensaje, posición, expresión, dados, total y fecha); el nodo solo lleva su id. Botón «Tirada de dados» o, en una línea propia, `/tirada 2d6+3 Ataque` y Intro.
  - **Sintaxis** (`Domain\Dice\Parser`): `2d6+3`, `1d20-1`, `3d6+1d4` (dados y constantes que suman o restan; `d%` es `d100`); `4dF` (Fate: -1, 0, +1); `5d10>=7` (reserva: cuántos dados llegan a 7; admite `>=`, `>`, `<=`, `<`, `=`); `5d10>=8f=1` (resta los que sacan 1); `4d6kh3`, `4d6dl1`, `2d20kl1` (quedarse con los más altos o bajos, o descartarlos: `kh`, `kl`, `dh`, `dl`); `3d6!`, `3d10!>=9` (el dado que saca el máximo, o cumple la condición, se vuelve a tirar). Mayúsculas y espacios alrededor de `+` y `-` no importan.
  - **Límites** (`Domain\Dice\Limits`, constantes): 10 tiradas y 300 dados por mensaje; 100 dados y 1000 caras por grupo; 10 grupos y 200 caracteres por expresión; 100 dados añadidos por las explosiones de un grupo. Una tirada que no se entiende o pasa un límite no se tira: se guarda con su error (`forum::messages.dice.errors.*`), se muestra con él y el resto del mensaje se publica. Pasar las 10 tiradas rechaza el documento (`too_many_rolls`).
  - **Nadie fabrica un resultado**: el esquema rechaza cualquier atributo que no sea `expression`, `reason`, `rollId` y `hidden`. Al guardar, `Application\Services\PostRolls` (dentro de la transacción de `ForumWriter`, también al editar como moderación) comprueba cada `rollId`: en un mensaje nuevo no puede haber ninguno, y al editar solo valen los de las tiradas vigentes de ese mismo mensaje, una vez cada uno y con la expresión con la que se tiraron (`unknown_roll`, 422).
  - **Tiradas ocultas** (#83): casilla «Oculta» en la tirada del editor, o `/tirada oculta 1d20+2 Sigilo`. Se tiran igual y quedan en `forum_dice_rolls` con `is_hidden` y quién tiró (`rolled_by`). `Application\Services\HiddenRolls` es lo único que decide, y falla cerrado (una regla que lanza, o un mensaje, tema o categoría que no aparece, oculta el resultado y no deja revelar):
    - **Ven el resultado** quien tiró; quien modera el tema (`ForumAccessInterface::canModerate`); y, en el espacio de una campaña, su dirección (`CategoryAccessPolicy::leadsSpace`, por el roster de la fuente). El resto lee «Tirada oculta: 2d6+3 Ataque», sin dados ni total, en HTML y en texto plano.
    - **Nada guardado lleva el resultado**: el texto plano del mensaje (`plain_text`, del que salen la búsqueda, los avisos, los correos, las menciones y las citas) se escribe para nadie en concreto (`RollView::of`). El resultado solo se pinta por lectora en `PostRenderer::toHtml()`. Tampoco hay caché del HTML.
    - **Revelar** (`POST /foro/tiradas/{id}/revelar`, `RollReveals`): quien tiró (si puede actuar en el foro) o la dirección de la campaña, si leen el tema; la moderación solo la ve. Doble confirmación. Es para siempre: `revealed_at` y `revealed_by` quedan en la tirada y la tirada dice «revelada por … el …» (el nombre se lee al pintar, así que al anonimizar sale el anónimo). Se rehace el texto plano del mensaje (y con él la búsqueda); no cuenta como edición ni crea versión. Respuestas: 403 si no puede, 404 si no lee el mensaje, 409 `not_hidden` / `already_revealed` / `removed`.
    - Al editar, una tirada ya hecha sigue como se tiró (oculta o no), diga lo que diga el nodo; la casilla queda bloqueada. Una tirada que añade la moderación al editar es suya. Copiar una tirada oculta da otra tirada oculta, nueva.
    - Las versiones anteriores (solo moderación) las pintan con el resultado, sin botón de revelar.
  - **Al editar** no se repite ninguna tirada: las que siguen, con su id, conservan lo que salió; una expresión nueva se tira una vez y queda «Añadida al editar» (`added_on_edit`); las que ya no están se marcan `removed_at` y siguen en el historial, y las versiones anteriores del mensaje las pintan como salieron. Al vaciar un mensaje borrado (`forum:purge-deleted-posts`) sus tiradas se borran con él.
  - **Se ve** la expresión, cada dado (descartados tachados y dichos «(descartado)»; explosiones marcadas y dichas «(explosión)»), el total y el motivo; en texto plano, `2d6+3 Ataque = 11`. Los colores salen de las variables del tema, así que valen en claro y oscuro.
- **Apartes fuera de personaje** (`ooc`): botón «Aparte fuera de personaje» del editor. Se ven con borde discontinuo, fondo apagado y el rótulo «Fuera de personaje» escrito, así que no dependen del color; en texto plano, «(Fuera de personaje) …». Las tiradas de dentro no dicen quién tira.
- **Texto plano**: sale del mismo documento (bloques por línea, listas con su marca, citas tras «> », menciones con el nombre del momento).
- **Borrar**: el autor borra su mensaje y en su sitio queda «Mensaje borrado». Quien modera sigue viendo el cuerpo y las versiones durante 30 días; después `forum:purge-deleted-posts` (cada día) los vacía y suelta sus imágenes y las de sus versiones anteriores, que el core borra si nada más las usa. Las de los mensajes vaciados antes de que se hiciera así siguen guardadas y salen sin uso en la biblioteca de medios: nada dice de qué mensaje eran.
- **Límite de envío**: *Mensajes por minuto y persona* en los ajustes (6 por defecto). Al pasarse responde 429 con `Retry-After`.

### Endpoints (JSON, con sesión)

| Método y ruta | Qué hace |
|---|---|
| `POST /foro/temas/{tema}/mensajes` | Responder (`{"document": …, "character": id \| null}`) |
| `PATCH /foro/mensajes/{mensaje}` | Editar el mensaje propio (sin `character`, conserva el personaje) |
| `DELETE /foro/mensajes/{mensaje}` | Borrar el mensaje propio |
| `GET /foro/mensajes/{mensaje}/versiones` | Versiones, para quien modera |
| `GET /foro/temas/{tema}/menciones?q=` | Personas que pueden leer el tema |
| `POST /foro/imagenes` | Subir una imagen |
| `POST /foro/imagenes/externas` | Copia del foro de una imagen de otro sitio (`{"url": …}`) |
| `POST /foro/incrustaciones` | Qué publicación es un enlace y su tarjeta (`{"url": …}`) |
| `POST` / `DELETE /foro/mensajes/{mensaje}/me-gusta` | Dar y quitar «me gusta» |
| `PUT /foro/temas/{tema}/seguimiento` | Nivel de seguimiento (`{"level": "following" \| "normal" \| "muted"}`) |
| `PUT /foro/c/{categoría}/seguimiento` | Seguir una categoría (`{"follow": true}`) |
| `GET` / `PUT /foro/preferencias` | Pestaña «Foro» de Ajustes de la cuenta: seguimiento automático y lo que se sigue |
| `GET /foro/personajes` | Pestaña «Personajes» de Ajustes de la cuenta: los personajes propios, las categorías a las que se pueden atar y los límites |
| `POST /foro/personajes` | Crear un personaje (multipart: `name`, `description`, `category`, `portrait`) |
| `POST /foro/personajes/{personaje}` | Cambiarlo (multipart; `remove_portrait` quita el retrato) |
| `POST /foro/personajes/{personaje}/retirar` y `/recuperar` | Retirarlo y recuperarlo |
| `DELETE /foro/personajes/{personaje}` | Borrarlo |

Lo que la persona no puede leer responde 404; lo que no puede hacer, 403.

### Añadir un nodo

Un nodo nuevo (por ejemplo, los apartes fuera de personaje) se añade en los dos lados:

1. **Servidor**: una clase que implemente `Application\Content\Contracts\NodeTypeInterface` (o extienda `Nodes\AbstractNodeType`), con su contenido, sus atributos tipados, su HTML (escapando todo el texto) y su texto plano. Se registra con la etiqueta `ForumServiceProvider::NODE_TYPES_TAG` (`$this->app->tag([AsideNode::class], self::NODE_TYPES_TAG)`), y el esquema la incluye.
2. **Editor**: una extensión de TipTap cuyo JSON tenga solo esos atributos, pasada en `extensions` de `PostEditor` (las de los nodos del núcleo, como `roll`, van en `editor/extensions/index.ts`) (y, si lleva botón, un `ToolbarItem` en `toolbarItems`). Conviene añadirla al fixture `tests/fixtures/editor-document.json`, que comprueban los dos lados.

### Componente

`resources/js/components/editor/PostEditor.vue`. La página le da `label`, y si procede `mentionsUrl`, `uploadUrl` (solo a quien tiene el permiso de subir imágenes), `maxImages` e `imageTypes` (de los ajustes), `externalImageUrl` y `externalImageHosts` (solo a quien tiene el permiso de imágenes de otros sitios), `embedUrl` y `embedServices` (los servicios activos), `draftKey` (borrador en el navegador por tema), `mentionNames` (nombres de las menciones del documento inicial) y `submitLabel`. Emite `submit` con el documento y expone `clear()`, `quote({ postId, text | content })`, `focus()` y `getDocument()`. Atajos: los de Markdown al escribir, Ctrl+Intro para enviar y Ctrl+K para el enlace; el Markdown pegado como texto se convierte.

## Novedades sin recargar

Con la página abierta, el foro pregunta por lo nuevo con consultas ligeras (JSON, `Cache-Control: private, no-store`). Se eligió un endpoint propio y no una recarga parcial de Inertia: una recarga vuelve a ejecutar el controlador de la página entera (presentadores, «me gusta», seguimiento), no sirve en las fichas (que no son páginas de Inertia) y no puede responder «nada nuevo» sin cuerpo.

- `GET /foro/temas/{tema}/novedades?despues=<n>[&cambiados=<n>,<n>…]` (público, 30 por minuto): los mensajes numerados posteriores al nº `n`, como los pinta la página (máximo 50; `more` dice si quedan), y los de `cambiados` (hasta 50 números, solo los que no pasan de `n`), que la página sustituye en su sitio. Cada mensaje se pinta para quien pregunta, con las reglas de la moderación y de las tiradas ocultas. Responde **204** si no hay ninguno, tras una sola lectura del índice `(discussion_id, number)`. Un tema que la persona no puede leer responde 404 igual que uno inexistente. Nunca salen mensajes pendientes de aprobación (no tienen número) ni se toca la marca de leído.
- `GET /foro/novedades[?temas=<id>,<id>…]` (con sesión, 20 por minuto, hasta 100 ids): `unreadFollowed` (temas seguidos, o de categorías seguidas con actividad en los últimos 90 días, con mensajes sin leer; se cuenta hasta 100) y `discussions` (el último mensaje de los temas pedidos que la persona puede ver; los demás faltan, sin distinguir). Las dos consultas leen por clave primaria, sin recalcular contadores.

En la web (`resources/js/live/`, `composables/`):
- `poller.ts`: pregunta cada intervalo (con ±10 % de variación), se detiene con la pestaña oculta y pregunta en cuanto vuelve a verse (así, con varias pestañas, solo pregunta la visible), espera el doble tras cada fallo hasta un tope y se detiene del todo con 401, 403 o 404.
- `transport.ts`: el contrato `LiveTransport` (`connect(contexto, alActualizar)` → `{ stop, refresh }`), su implementación por consulta, `pollingTransport`, y `realtimeTransport`, que escucha un canal y vuelve a la consulta mientras el canal no está en directo (ver «Tiempo real»). `useNewPosts` y `useForumPulse` no saben cuál corre.
- Tema abierto (página del foro, solo en la última página, y ficha, salvo cerrado): cada 20 s; los nuevos se añaden al final y `NewPostsNotice` avisa «N mensajes nuevos» en una región `role="status"` educada que ya existe antes del cambio, sin mover la página ni el foco. La ficha nunca pide el mensaje de apertura. El lector de marcas observa también los mensajes que llegan: **llegar no marca nada como leído**, solo verlos en pantalla, con la regla de continuidad de siempre.
- Lista: cada 60 s, solo con sesión. `DiscussionList` marca «Con novedades» los temas cuyo último mensaje es posterior al que se pintó y ofrece «Actualizar la lista». El punto del enlace «Foro» del menú (`unreadFollowed`) lo pinta el core con `useMenuBadges` (GuildForge#534).

## Tiempo real

Con la difusión del core activada (core ≥ 3.61, #493; opcional por instalación) las páginas dejan de preguntar a su ritmo mientras su canal está en directo y solo preguntan cuando un mensaje dice que algo cambió. Por los canales solo viajan ids y números; el contenido se pide por las mismas rutas de «Novedades sin recargar», que vuelven a comprobar el acceso. Sin difusión, o mientras la conexión no está en directo, todo funciona como antes, por consulta.

Canales (`ForumChannels`, `registerRealtimeChannels()`), todos privados y concedidos por la misma regla que la página a la que sirven; fallan cerrados (id que no es un uuid en minúsculas, registro que no existe, comprobación que lanza):

| Canal | Quién escucha | Eventos |
|-------|---------------|---------|
| `forum.discussion.{id}` | quien puede leer el tema (`ForumAccessInterface::canRead`: un tema oculto, su moderación; uno pendiente, su autor y su moderación; alguien suspendido mientras lee, igual que la página) | `post.created` {number}, `post.changed` {number}, `discussion.changed`; susurro `typing` {user} |
| `forum.category.{id}` | quien ve la categoría (`CategoryAccessPolicy::canView`) | `discussion.activity` {discussion, number}, solo de temas visibles para cualquiera que lea la categoría |
| `forum.account.{id}` | la propia cuenta | `pulse.changed` |

Qué se publica (`ForumLiveSignalsInterface`, a través de `RealtimePublisherInterface`, después del commit; sin difusión no se publica ni se encola nada):
- Un mensaje que recibe número (respuesta, tema nuevo, aprobación): `post.created` en su tema, `discussion.activity` en su categoría y, desde `SignalFollowersJob` (en cola, en lotes de 200), `pulse.changed` a quien sigue el tema, su categoría o la categoría madre y puede leerlo ahora, salvo su autor.
- Edición, borrado, moderación de un mensaje, «me gusta» y tirada revelada: `post.changed`. Cerrar, renombrar, mover, ocultar, unir, separar o borrar el tema: `discussion.changed` (en una unión, en los dos).
- Llegar al final de un tema, marcar como leído y cambiar lo que se sigue: `pulse.changed` a la propia cuenta.

En la web, `live/channels.ts` (`useChannelFeed`, `useChannelFeeds`) envuelve `useRealtimeChannel` del core y solo se suscribe mientras un transporte lo tiene abierto (en un tema, solo en su última página). `liveNewPosts` pide lo posterior al último mensaje que tiene la página y los `cambiados` que tiene; `livePulse` pide el resumen con una pausa mínima de 10 s entre preguntas (el menú y una lista comparten el límite de 20 por minuto). Una lista escucha las categorías de sus filas (`categoryId`), cinco como mucho; con más sigue por consulta. Cada vez que el canal pasa a estar en directo, el transporte pregunta una vez para ponerse al día.

«Escribiendo…» (`useTyping`, `TypingNotice`) va por susurros, que nunca pasan por la aplicación: se envía solo el id propio, como mucho cada 3 s y solo al teclear en el editor; lo que llega se valida (id de cuenta, nunca el propio, como mucho 10 personas) y el nombre sale de lo que la página ya enseña o queda en «Alguien está escribiendo…». Se borra a los 6 s o cuando llega el mensaje de esa persona. No se guarda nada.

## Búsqueda

El foro ofrece al buscador del sitio dos tipos de documento (`registerSearchSources()`, core ≥ 3.36):

- `forum-discussion`: el título y el mensaje de apertura de cada tema.
- `forum-post`: cada respuesta (el mensaje nº 1 es del documento de su tema), en su propia dirección `/foro/t/<n>-<título>/<respuesta>`.

En `/buscar` salen como las pestañas «Temas del foro» y «Mensajes del foro».

**Qué se indexa.** La audiencia de un documento sale de la regla de lectura de su categoría: «Cualquiera» es público, «Cuentas» es cualquier cuenta y «Socios» es asociación. Una subcategoría toma la más estricta entre la suya y la de su categoría madre. Lo que el buscador no sabe decir (roles, la plantilla de una campaña) **no se indexa**: falla cerrado, y esos temas se encuentran navegando. Tampoco lo que depende de un módulo que falta: al habilitar o deshabilitar un módulo, `search:sync` del core lo rehace todo y lo saca o lo devuelve. Tampoco se indexa lo que está oculto, lo que espera aprobación (temas o respuestas) ni lo que borró su autor. Los autores, los motivos de moderación y los datos privados no llegan nunca al índice.

**Cuándo se actualiza.** Al publicar, editar, aprobar, ocultar, mostrar, mover, renombrar o borrar (`ForumSearchObserver`, sobre los eventos de los modelos; los borrados y los movimientos pasan por el modelo para que los dispare), y cuando cambian el nombre, la lectura o la madre de una categoría (un trabajo en cola, `RefreshForumSearchJob`, que repasa sus temas y respuestas). Un fallo del índice se registra y nunca rompe una escritura del foro. La reconciliación diaria del core (`search:sync`) lo deja todo en su sitio, y al desactivar o desinstalar el módulo vacía sus filas.

**Comprobación al leer.** Entre una escritura y el trabajo en cola que reescribe `search_documents`, un mensaje que la moderación acaba de ocultar, un tema movido a una categoría más cerrada o una categoría que deja de verse por falta de un módulo seguirían saliendo en `/buscar` y en el panel de la cabecera. Por eso `DiscussionSearchSource` y `PostSearchSource` implementan `ChecksSearchHits` (core ≥ 3.58, #533): el core les pregunta, una vez por página y tipo, cuáles de los ids siguen siendo visibles para quien busca. `ForumSearchHitChecks` lo decide con las mismas consultas que los documentos (`ForumSearchDocuments::discussions()` y `replies()`) y con `CategoryAccessPolicy::canView()` sobre la categoría de ahora: una consulta para las filas del lote y otra para las categorías, sin una por id. Los ids que no son uuid se descartan sin consultar, algo que no es una cuenta no lee nada, y si la comprobación lanza una excepción el core no enseña ningún resultado de ese tipo en esa página. Solo quita resultados: el refresco sigue siendo quien reescribe el índice.

**Fragmento retirado.** Un tema cuyo mensaje de apertura acaba de ocultar la moderación sigue visible, pero su documento guardado aún lleva el texto de ese mensaje hasta que el refresco lo reescribe. Por eso `DiscussionSearchSource` implementa también `WithholdsSearchSnippets` (core ≥ 3.60, #550). El core le pregunta, una vez por página, qué temas tienen el texto guardado caducado, y los enseña con el título y sin fragmento. `ForumSearchDocuments::withoutVisibleOpening()` aplica la misma regla que el cuerpo del documento (el texto del mensaje n.º 1 solo mientras está visible), en una consulta para todo el lote. Los ids que no son uuid se descartan sin consultar. El `meta` del tema es el nombre de la categoría, que no se oculta. Las respuestas no lo necesitan: una respuesta oculta desaparece entera con `ChecksSearchHits`.

**Buscar dentro del foro.** `/foro/buscar?q=<texto>[&categoria=<slug>][&pagina=<n>]` usa el mismo motor (Meilisearch o la base de datos de reserva) limitado a los dos tipos y, además, comprueba cada resultado contra las tablas: un índice atrasado nunca enseña un mensaje que ya está oculto o borrado, ni una categoría que el lector ya no puede leer. Mira los 100 primeros resultados del motor (y avisa si hay más), en páginas de 10. Un fallo del motor da una página con el aviso, nunca un 500. Es una página con `noindex`, con un límite de 60 peticiones por minuto.

## Biblioteca de medios

El foro tiene dos fuentes de medios (`registerMediaSources()`): `forum.posts` (`PostImageMediaSource`, carpetas `forum/posts/` y `forum/external/`) y `forum.characters` (`CharacterPortraitMediaSource`, `forum/characters/`). Necesitan el core ≥ 3.91: marcan como ocultos (`MediaUsageDTO::$hidden`, #830) los usos que no lee cualquier miembro y les dan un título neutro. El borrado no cambia: un fichero con usos ocultos sigue en uso.

**Qué se ve.** Las dos fuentes declaran `ShowsMediaPreviews` (core#837) y `ConcealsUnusedMediaFiles` (core#843, forum#157). La biblioteca enseña la miniatura de las imágenes de lo que lee cualquier miembro y tapa el resto:

- los usos marcados como ocultos (abajo);
- los ficheros sin ningún uso de las tres carpetas. Pueden ser privados y nada los distingue: las imágenes de un tema borrado de una categoría privada, las de un mensaje vaciado antes de que se soltaran solas, las que se suben mientras se escribe y nunca se envían, y los retratos que se cambian o que deja un personaje borrado.

Las fuentes no implementan `ReleasesMediaThroughCoreInterface`, así que la biblioteca no ofrece las imágenes del foro en «Elegir de la biblioteca». Tras instalar la versión que declara las marcas, las imágenes siguen tapadas hasta la siguiente sincronización: la que encola el core al actualizar el módulo, o «Actualizar» en la biblioteca.

- **Qué cuenta como visible**: lo que lee cualquier miembro. Es la regla del contrato de actividad, en un único sitio: `ActivityCategories` para las categorías y `Infrastructure\Queries\EveryMemberReads` para mensajes y temas. La usan `EloquentActivitySubjectsQuery` y `PublicForumImages`. Hace falta:
  - un mensaje visible, numerado y publicado;
  - en un tema numerado, ni oculto ni a la espera de aprobación;
  - en una categoría que lee cualquiera o cualquier cuenta, con su madre, y solo mientras exista lo que la alimenta;
  - con el foro abierto.

  Además, solo cuenta la versión actual del mensaje: lo que sale solo en versiones anteriores lo lee únicamente la moderación.
- **Qué se marca oculto**: las imágenes, también las miniaturas de las incrustaciones, de:
  - mensajes ocultos, pendientes o borrados;
  - temas ocultos o a la espera de aprobación;
  - categorías para socios, para un rol o para el reparto de una campaña;
  - todo el foro mientras está en vista previa;
  - versiones anteriores.

  También los retratos de personajes que no hablan en ningún mensaje que lea cualquier miembro, como uno recién creado o un PNJ de un espacio de campaña.
- **Títulos neutros**: un uso oculto se titula «Mensaje del foro» o «Personaje del foro», sin el tema, el número ni el nombre. La imagen de una versión anterior de un mensaje público conserva el título del tema.
- **Refresco**: el foro ya cuenta al contrato de actividad cada mensaje cuyos lectores o cuyo título pueden cambiar. Son los cambios al aprobar, ocultar, mostrar, borrar, mover, dividir o fusionar, al renombrar un tema y al cambiar quién lee una categoría (también su madre) o «Acceso al foro». `RefreshForumImagesOnActivity` escucha esos `ActivityRecorded` de `forum.post` y, después de confirmar la transacción, refresca:
  - las imágenes del mensaje, solo si sus documentos nombran una imagen o una incrustación, o si el mensaje ya no existe;
  - el retrato de su personaje, una vez por personaje y petición o trabajo.

  El personaje que un mensaje deja, y los de los mensajes de un tema que se borra, se refrescan desde los eventos del modelo.
- **Ventana en la que el refresco falla abierto**: entre un cambio y su refresco, el índice conserva la marca de antes, y el refresco va en cola. Si el refresco falla (por ejemplo, porque no se pueden leer los ajustes de acceso o las reglas de una categoría), la fila se queda como estaba hasta el `media:sync` de cada noche, y el core sigue tratando la fuente como al día. Lo mismo pasa con lo que cambia al habilitar o deshabilitar el módulo del que depende una categoría, que nadie avisa. Con la marca declarada, en esa ventana la biblioteca puede enseñar una imagen que acaba de volverse privada (un mensaje recién ocultado, un tema movido a una categoría para socios). Lo cierra el core cuando deje de contar como al día una fuente con un refresco fallido (core#844).
- **Sincronización completa**: si los ajustes de acceso o las reglas de una categoría no se pueden leer, la sincronización de la fuente falla y el core oculta sus ficheros; nunca los enseña.

## Perfil público

El foro pone su actividad en el perfil público de cada persona, `/miembros/<dirección>` (core ≥ 3.79, #742; `registerProfileSections()` y `registerProfileStats()`):

- **«Últimos mensajes en el foro»** (`forum.latest-posts`, región principal, encendida por defecto, `components/profile/LatestPostsSection.vue`): los 5 últimos mensajes, cada uno con el título del tema (que enlaza al propio mensaje), la categoría, la fecha y un extracto en texto plano de 200 caracteres. El extracto sale del documento sin las citas (son palabras de otra persona) y sus menciones solo nombran por el nombre público: una cuenta sin él sale como «@alguien», y una que ya no existe, como en el foro («@cuenta eliminada»). Las tiradas dicen su expresión y su motivo, nunca el resultado. Sin nada que enseñar no se dibuja (`NothingToDrawException`).
- **«Mensajes en el foro»** (`forum.posts`) y **«Temas abiertos»** (`forum.topics`): los contadores, sin enlace, porque el foro no tiene una lista de los mensajes o los temas de una persona (el filtro `?autor=` es de cada tema). Con 0 no se enseñan (`null`): un 0 diría que la persona no escribió nada cuando quizá escribió donde quien mira no puede leer.

Todo se decide para quien mira con las reglas del propio foro (`Application\Services\ProfileActivity`, ligado por petición y compartido por la sección y los contadores):

- Con el foro en vista previa, quien no lo puede ver (`ForumVisibility::isVisibleTo()`) no recibe nada.
- Solo las categorías que puede leer (`ForumBrowser::readableCategories()`), y en ellas solo los mensajes visibles de temas visibles: nunca lo oculto, lo borrado, lo pendiente de aprobar ni los temas ocultos o en espera, tampoco para la moderación ni para la propia persona. El perfil no es sitio para moderar.
- Lo escrito como un personaje compartido solo cuenta y sale para quien puede saber quién lo escribió: su autor, la moderación de la categoría y quien modera el personaje (`PostContentPresenter::charactersHidingTheirWriter()`, la misma regla que el tema y el filtro por autor). Lo escrito como personaje propio por alguien sin nombre público sigue `hidesCharacterPostsOf()`. Fuera de personaje y en personaje cuentan igual. Un tema abierto como personaje compartido tampoco cuenta para los demás, aunque su primer mensaje esté oculto o borrado: los personajes se deciden sobre los mensajes que se cuentan y sobre el primer mensaje de cada tema de la persona.
- Las consultas son pocas y acotadas (`EloquentProfileActivityQuery`, índice `forum_posts_author_activity_idx` sobre autor, estado y publicación): las categorías, los personajes usados (y, si los hay, sus fichas, las categorías a las que están atados de una vez con `CharacterRules::boundCategoriesOf()`, y el nombre público de la persona), la lista, los nombres de sus menciones y una por contador; ninguna crece con los mensajes ni con los personajes. Las plantillas de los espacios de campaña se piden a su módulo una vez por espacio y petición, como en cualquier página del foro (las categorías que se pueden leer y moderar las consultan), no una por personaje: crecen con el número de espacios del sitio. Si las categorías de los personajes no se pueden leer, se informa una vez y nadie salvo la moderación de todo el foro los ve ni los modera.

## Actividad

El foro cuenta al contrato de actividad del core quién escribió qué (core ≥ 3.86, #774; `registerActivitySources()`), para que otros módulos (los logros) lo usen sin depender del foro:

- **`forum.post`** (tipo `forum_post`, papel `author`): cada mensaje que cuenta, para quien lo escribió, en la fecha en que se publicó (o se aprobó). El mensaje de apertura de un tema cuenta como un mensaje más.
- **`forum.discussion`** (tipo `forum_discussion`, papel `author`): cada tema que cuenta, para quien lo abrió, en la fecha en que se abrió. Va aparte de su mensaje de apertura.

**Qué cuenta.** Solo lo que cualquier cuenta puede leer, decidido sin mirar quién pregunta (se lee en trabajos en cola):

- Las categorías que lee cualquiera o cualquier cuenta, con la misma regla que el buscador (`ForumSearchAudiences`, a través de `Application\Activity\ActivityCategories`): una subcategoría necesita que su madre también, y nada de lo que depende de un módulo que falta. Las de socios, roles o la plantilla de una campaña no cuentan nunca. Con el foro en vista previa no cuenta nada; «Acceso al foro» se lee de su fila guardada en cada consulta (`StoredForumAccessInterface`), no de la configuración con la que arrancó un trabajador de la cola.
- Mensajes visibles y numerados de temas visibles, numerados y que no esperan aprobación. Nunca lo pendiente de aprobar, lo oculto ni lo que borró su autor.
- Un tema solo mientras tiene algún mensaje visible.
- Lo escrito como personaje propio (o como uno borrado después) cuenta para quien lo escribió solo si tiene nombre público: sin él, el foro nunca une esos mensajes a la cuenta (`CharacterWriterNames`, el filtro por autor). Lo mismo para un tema abierto como personaje propio. Fuera de personaje cuenta siempre.
- Lo escrito como **personaje compartido no cuenta**: el personaje se nombra a sí mismo y oculta a quien lo escribe, y el hecho lo revelaría. Un personaje compartido no puede abrir un tema.
- Nunca lo que escribe la cuenta del sistema (el bot `forum.publisher`; los temas automáticos), que la actividad deja fuera por ser un bot, ni un mensaje sin cuenta.

**Lo que no se puede leer no es «no cuenta».** Si no se puede leer el ajuste guardado, la regla de una categoría o el registro de publicaciones del core, la fuente lanza una excepción: el core la lee como `Failed` y quien consume no borra nada. Las páginas del foro siguen fallando cerradas, como siempre.

`history()` recorre por id, en páginas, con un cursor opaco propio de cada fuente; uno que no se puede leer lanza `InvalidArgumentException`. `describe()` da el título del tema (y «Mensaje N de «…»» para un mensaje) con su dirección, solo a quien puede leerlo según `ForumAccessInterface`, con una consulta por tipo.

**Cuándo se publica.** `ActivityPublisherInterface::recorded()` desde los eventos de los modelos (`Infrastructure\Activity\ForumActivityObserver`, como el buscador), así que cada camino que escribe queda cubierto: publicar, aprobar, ocultar y mostrar (mensajes y temas), borrar (el autor sus mensajes, la moderación un tema con todos sus mensajes), mover, dividir y fusionar temas, y cambiar de personaje al editar. Una edición que solo cambia el texto no publica nada. Un mensaje publica también su tema (y el tema del que sale, al dividir o fusionar), porque un tema cuenta mientras tenga algún mensaje visible.

Lo que afecta a muchos va a la cola tras el commit (`PublishForumActivityJob`): un trabajo que solo reparte ids en lotes de 200 temas o 500 mensajes y uno hijo por lote. Un lote de temas publica los temas y reparte sus mensajes en lotes propios, por grandes que sean los temas, así ningún trabajo publica más de un lote ni crece con el foro, y un reintento empieza por su propio lote. Pasa con:

- los mensajes de un tema que se oculta, se muestra, se mueve o se aprueba;
- todo lo de una categoría (y sus subcategorías) cuando cambia quién la lee, su madre o la publicación de la que depende;
- todo el foro cuando cambia «Acceso al foro» en sus ajustes;
- lo que una persona escribió como personaje y los temas que abrió, cuando gana o pierde el nombre público.

Los mensajes de un personaje borrado (`character_removed`) son siempre de personajes propios: `CharacterService::delete()` nunca borra un personaje compartido con mensajes (se retira). Aun así, si otro camino lo borrara, el observador publica antes sus mensajes.

**Límites conocidos.** Habilitar o deshabilitar el módulo del que depende una categoría («Mesas», «Campañas», los espacios de campaña) no publica nada: sus temas empiezan o dejan de contar sin aviso hasta que algo los vuelva a publicar o quien los consume recalcule desde `history()`.

## Totales de un periodo

El foro dice cuánto se escribió en un periodo con el contrato de totales del core (core ≥ 3.131, #1333, `docs/modules/period-totals.md`), para la memoria anual y cualquier otro resumen. Lo hace `Infrastructure\PeriodTotals\ForumPeriodTotalsSource`, de tipo `forum.activity`, registrada con `registerPeriodTotalsSources()`:

| Clave | Nombre | Qué cuenta |
|---|---|---|
| `discussions` | Temas nuevos | Los temas abiertos en el periodo, mientras tengan algún mensaje visible |
| `posts` | Mensajes, incluido el que abre cada tema | Los mensajes visibles escritos en el periodo. El que abre un tema es uno más, como en [Actividad](#actividad) |

Del módulo solo salen esas dos cifras, con claves y nombres fijos (`forum::messages.period_totals`). Por eso cuentan todo lo que escribieron las personas, también lo que el contrato de actividad deja fuera, y **su suma no coincide con la de los logros**. No hay totales por categoría: dirían que existe una que no todo el mundo puede leer.

- **Cuentan** todas las categorías, las lea quien las lea (las de socios, las de unos roles, los espacios de campaña, las de un módulo que ya no está), y todos los autores: personajes propios y compartidos, cuentas sin nombre público, desactivadas, anonimizadas o eliminadas.
- **No cuentan** lo que borró su autor o la moderación, los mensajes ocultos, los temas ocultos con todo lo que llevan, lo pendiente de aprobar ni lo que escribe la web: la cuenta del foro (los temas automáticos y sus avisos) y cualquier otro bot. En un tema automático sí cuentan las respuestas de las personas.
- **La fecha es la de cuándo se escribió** (`created_at`), no la de cuándo se aprobó (`published_at`, la que usa la actividad): un mensaje del 31 de diciembre aprobado el 2 de enero es del año en que se escribió. Editarlo, moverlo o llevarlo a otro tema no la cambia. Una importación de otro foro tiene que guardar en `created_at` la fecha original.
- **Separar y unir temas**: el tema que sale de separar mensajes cuenta como uno más, en la fecha en que se publicó su primer mensaje. El que se une a otro deja de contar y sus mensajes siguen contando.
- **"Acceso al foro" no influye**: lo escrito en vista previa cuenta si sigue visible. El foro no guarda cuándo se abrió, y volver a la vista previa dejaría a cero años que ya se contaron.
- **La cifra es la de lo que hay hoy**, así que la de un periodo antiguo puede cambiar al leerla otra vez. Baja cuando alguien borra un mensaje suyo o la moderación oculta o borra algo, y sube cuando se vuelve a mostrar o se aprueba lo que esperaba. Nada se borra solo por antigüedad: a los 30 días se vacía lo que borró su autor, que ya no contaba.

**Límite conocido.** Si el core no acepta adoptar como bot la cuenta con la que el foro escribía antes (ver [Temas automáticos](#temas-automáticos)), el ajuste pasa a nombrar al bot nuevo y lo que escribió la antigua cuenta como de una persona, igual que en [Actividad](#actividad).

Se cuenta en la base de datos, con una consulta por total y otra para saber cuál es la cuenta del foro. La respuesta es la misma para cualquiera: no pregunta a las reglas de acceso ni a la sesión. Si algo no se puede leer, lanza la excepción y el core lo da por no leído, nunca por 0.

## Analítica de uso

El foro declara qué se usa de verdad en la analítica del core (core ≥ 3.105, #943 y #944), para saber qué funciones sirven. Solo valores cerrados y sí o no: nunca un título, un texto, una nota, un nombre, el slug de una categoría ni el id de nada.

**`category`.** Las categorías son datos de la administración, así que su nombre y su slug nunca salen. La propiedad es la clave de una categoría del sistema (`game-tables`, `campaigns`, `events`), `other` para cualquier otra categoría que lee todo el mundo, o `private` para la que no lee todo el mundo (también una del sistema que se restringió). Un sitio con categorías privadas no revela cuáles ni cuántas (`ForumUsageCategory`).

| Evento | Origen | Propiedades | Cuándo |
|---|---|---|---|
| `forum.thread.created` | servidor | `category`, `character` (el primer mensaje lo escribe un personaje), `awaiting_approval` | `DiscussionStarter::start()`, ya guardado. El primer mensaje del tema no cuenta además como mensaje |
| `forum.post.created` | servidor | `category`, `character` | `PostingService::reply()`: una respuesta, nunca el primer mensaje de un tema |
| `forum.reaction.added` | servidor | `category` | `PostLikeService::like()` solo si el «me gusta» se añadió; repetirlo o quitarlo no cuenta |
| `forum.thread.followed` | servidor | ninguna | `FollowService::setLevel()` cuando la persona elige «Seguir» y no seguía el tema. No cuenta el seguimiento automático al escribir ni el de la preferencia |
| `forum.category.followed` | servidor | ninguna | Seguir una categoría que no se seguía |
| `forum.post.reported` | servidor | `reason` (`spam`, `offensive`, `off_topic`, `personal_data`, `other`) | `ReportService::report()` tras el commit. La misma persona con su denuncia abierta no cuenta de nuevo; nunca la nota |
| `forum.reply.quoted` | navegador | ninguna | `ReplyBox.vue`, al insertar una cita |

Lo que ocurre solo en el panel (moderación, categorías, ajustes) ya lo cuentan los eventos automáticos `panel.*` del core. «Escribir como personaje» no es un evento aparte: es el booleano `character` de los dos primeros.

**Filtros** (`core.filter.applied`, con `trackFilter()` en el gestor que aplica el filtro, nunca en un observador):

| Página | Filtro | Valores |
|---|---|---|
| `Forum/Index`, `Forum/Category` | `show` | `unread`, `following`; «Todos» envía `none` |
| `Forum/Index`, `Forum/Category` | `topic` | abierto (las claves llevan un UUID) |
| `Forum/Search` | `q` | abierto: solo que se usó, nunca el texto |
| `Forum/Search` | `category` | abierto: nunca una lista de slugs, que delataría las categorías privadas |

Las pruebas (`tests/Integration/Usage`) usan los ayudantes del core: declaraciones válidas, un evento en el punto correcto y ninguno fuera del catálogo.

## Qué nombre se enseña

El nombre de la cuenta (`users.name`), que suele ser el nombre y los apellidos reales, es solo para el equipo (forum#227). `AccountDirectoryInterface` es el único sitio que da nombres de cuentas en la web y nunca lo devuelve:

| Dónde | Con nombre público | Sin nombre público |
|---|---|---|
| Autor de temas y mensajes, citas, menciones, "me gusta", listas, versiones, tiradas reveladas, cola de moderación de la web, avisos, correos y resumen diario | El nombre público | "Participante sin nombre público" |
| Mensajes como personaje propio | El nombre público | El personaje, o "Personaje eliminado" (ver [Personajes](#personajes)) |
| Extractos del perfil público | El nombre público | "@alguien" |
| Página de moderación del panel | El nombre de la cuenta | El nombre de la cuenta |

- El foro pide un nombre público para escribir, así que sin él solo quedan mensajes anteriores a esa regla. Las cuentas anonimizadas y los bots salen como siempre.
- **Texto guardado**: cada mensaje guarda además su texto plano (`forum_posts.plain_text`), con los nombres de quien se mencionaba al escribirlo. Lo usa el buscador. Los extractos de los avisos se escriben con los nombres de ahora. Un mensaje antiguo que menciona a alguien que entonces no tenía nombre público puede tener ahí el nombre de la cuenta, aunque ahora ya lo tenga. `ForumWriter::changePlainText($id, static function (): void {})` lo escribe otra vez desde el documento y actualiza el buscador, sin marcar el mensaje como editado.
- **Citas**: una cita copia como texto las palabras citadas, también el nombre de quien se mencionara en ellas, y ese texto se queda en el mensaje que cita (el autor de la cita sí se busca al pintarla). Por eso lo que se ofrece para citar (`quoteText`), lo que se comprueba al guardar la cita y la descripción de la página no salen del texto guardado, sino de `PostRenderer::textsNow()`, con los nombres de ahora. Si después cambia el nombre público de quien se mencionaba, la cita conserva el de entonces.
- `AccountNameNeverShownTest` recorre estas salidas y falla si vuelve a salir el nombre de la cuenta.

## Tarjeta del autor

El nombre de quien escribe un mensaje abre su tarjeta (forum#134, core ≥ 3.81): el nombre fuera de personaje, o el de «por …» en personaje. `ForumPresenter::posts()` da a cada mensaje `authorCardUrl` solo donde el mensaje nombra a una persona: nunca en un personaje compartido cuyo autor no puede conocer quien mira (`authorHidden`), en un personaje propio de alguien sin nombre público ni en los mensajes de la cuenta del foro.

Un autor que es un bot del core (forum#170, core ≥ 3.96) lleva la etiqueta «Bot» y nunca abre tarjeta. `ForumPresenter` pregunta una vez por página a `BotsInterface::describe()` por los autores mostrados. Así, cada mensaje lleva `authorIsBot` y cada fila de las listas de temas lo lleva para el autor del tema y para el del último mensaje. Solo es cierto donde se nombra la cuenta misma, nunca un personaje. `PostItem.vue` y `DiscussionListItem.vue` dibujan `BotBadge` (`@/components/ui/BotBadge.vue`, API pública del core) junto al nombre.

- **Endpoint**: `GET /foro/mensajes/{post}/autor` (`forum.posts.author`, JSON, `Cache-Control: no-store, private`). Parte del mensaje, nunca de una cuenta (`Application\Services\AuthorCards`): un mensaje publicado de un tema que se puede leer, o pendiente para su autor y la moderación, y solo si la página nombra a su autor con la misma regla (`PostContentPresenter::namesWriter()`, sin dibujar el mensaje). Lo demás responde lo mismo que un mensaje que no existe (404), y el core ni siquiera recibe la pregunta.
- **Contenido**: `profile` es la tarjeta del core para quien mira (`ProfileCardServiceInterface::card()`, con su regla de acceso), o `null` si no puede ver el perfil; entonces la tarjeta enseña lo que ya está en el mensaje (nombre, avatar y título). El foro añade `title` (el título de miembro), `postCount` (sus mensajes que quien mira puede leer en todo el foro, con las reglas de la sección del perfil: `ProfileActivity`, categorías legibles; solo con un perfil que se puede ver, y `null` sin ninguno), `topic` (los que lista el filtro por autor en ese tema, `ConversationReader::countByAuthor()`, y la dirección filtrada) y `block` (si quien mira la ignora, con la dirección del perfil `handle` y las rutas de bloqueo del core; `null` para invitados, en los mensajes propios, sin un perfil que quien mira pueda ver, para quien aún tiene que verificar su email y mientras se impersona). Nunca el nombre de cuenta ni el email; el id solo va, como en la página, en la dirección del filtro.
- **Acciones**, cada una solo si procede: «Ver perfil», «Mensaje privado» (el `messageUrl` del mensaje), «Ver sus N mensajes en este tema», «Ignorar» / «Dejar de ignorar» (el bloqueo del core: `POST /mensajes/bloqueos` con `{handle}` y `DELETE /mensajes/bloqueos/{handle}`) y, para la moderación de todo el foro, «Poner título» o «Cambiar título» y «Suspender», que abren los diálogos del propio mensaje.
- **Límite**: 30 tarjetas por minuto y persona (o dirección), `forum-author-cards`, con `ThrottleWhereListed` del core: cuenta dentro de la red de seguridad de la impersonación y su 429 lleva las cabeceras del grupo web.
- **Navegador**: `components/forum/AuthorCard.vue`, un botón con `aria-expanded` como el menú de moderación; Escape o un clic fuera la cierran y el foco vuelve al nombre. En pantallas estrechas es una hoja que sube desde abajo. La página del tema y el hilo de una ficha guardan las tarjetas por persona mientras están abiertos (`composables/useAuthorCards.ts`); una petición fallida no se guarda.

## Insignias destacadas

Junto al nombre de quien escribe van hasta tres insignias destacadas de su perfil (forum#152, core ≥ 3.86, #776), en la cabecera de cada mensaje y en la tarjeta del autor. El foro no sabe de dónde salen: las pide al contrato del core (`ProfileBadgesInterface::forAuthors()`), así que funciona igual con cualquier módulo que las dé, y sin ninguno no aparece nada.

- **Una llamada por respuesta**: `Application\Services\PostAuthorBadges` reúne los autores de todos los mensajes (cada uno una vez) y llama una sola vez a `forAuthors()` con quien mira; `Http\Presenters\AuthorBadgesPresenter` añade `authorBadges` (lista, vacía si no hay) a cada mensaje en la página del tema, en sus novedades (`/foro/temas/{id}/novedades`) y en el hilo de una ficha. Las vistas previas de las referencias no las llevan.
- **Visibilidad**: la decide el core con la regla del perfil público (nada de un perfil oculto o que quien mira no puede ver, y falla cerrado). El foro no hace comprobaciones propias de visibilidad.
- **Personajes**: siguen al nombre: solo donde el mensaje nombra a una persona (los mismos `authorHidden` y `unnamedWriter` que el nombre). Nunca en un personaje compartido, tampoco para la moderación ni para quien lo escribe. En personaje, solo si quien escribe tiene nombre público (`AccountDirectoryInterface::publicNamesOf()`, la misma regla que `CharacterWriterNames`), también para la moderación y para la propia persona; esos autores ni siquiera se le preguntan al core. Un personaje propio que quien mira no puede ver nombra a quien lo escribe por su nombre público, así que lleva sus insignias (los compartidos siempre se ven, `CharacterRules::maySee()`). La cuenta del foro no lleva insignias.
- **Tarjeta del autor**: son las `badges` de la tarjeta del core (`profile.badges`), que ya pasan por la regla del perfil. `AuthorCards` las quita con la misma regla de la cabecera (`PostAuthorBadges::cardShowsBadges()`): la tarjeta de un mensaje como personaje compartido, que solo abren quien lo escribe y la moderación, no lleva insignias.
- **Navegador**: `ProfileBadges.vue` del core (API pública) con `size="sm"`. Fuera de personaje van al lado del nombre, fuera del elemento que da nombre al mensaje; en personaje, en la línea «por …» de quien lo lleva, nunca junto al personaje. Lo que contiene la lista (la línea «por …», el nombre y la tarjeta) son `div`, nunca `p` ni `span`. Si no caben bajan enteras a la línea siguiente (como las marcas de #76); solo se recorta un nombre muy largo.

## Personajes

Cada cuenta escribe como sus personajes, para que las partidas se lean como una historia.

- **Personaje** (`forum_characters`, `Domain\Entities\Character`): nombre (60 caracteres), descripción corta (300) y retrato opcional; sin retrato se muestran las iniciales. 30 por cuenta, retirados incluidos. Se gestionan en la pestaña «Personajes» de Ajustes de la cuenta (ranura `profile-sections`) y desde el editor, con «Nuevo personaje…».
- **Retratos**: se suben con el formulario, en los formatos de imagen de los ajustes (nunca SVG), hasta 2048 KB (o menos, si los ajustes piden menos), y se reducen a 512 px. Se guardan en `forum/characters/<año>/<mes>/`, carpeta de la fuente de medios `forum.characters`: la biblioteca de medios sabe de dónde vienen y da por sin uso los que se cambian o quedan de un personaje borrado. La biblioteca solo enseña los de personajes que hablan en algún mensaje que lee cualquier miembro, y tapa los demás, también los que no usa nadie ([Biblioteca de medios](#biblioteca-de-medios)).
- **Atado a una categoría**: solo se ofrece en ella y en sus subcategorías, y solo lo ve quien puede leerla (`CategoryAccessPolicy`). A quien no la lee, sus mensajes le muestran la cuenta, como fuera de personaje. Si la categoría se borra, el personaje deja de estar atado.
- **Hablar como**: encima del editor (responder, editar el mensaje propio y abrir tema) se elige el personaje o «Fuera de personaje». Al responder se propone el último personaje que la persona usó en ese tema, sin contar sus mensajes fuera de personaje, si aún puede usarlo. El mensaje muestra el retrato y el nombre del personaje y, debajo, «por» quien lo lleva. Las tiradas de un mensaje en personaje dicen quién tira («Arwen tira»), salvo las de un aparte `ooc`.
- **Seguridad**: el servidor comprueba el personaje cada vez que se publica o se edita un mensaje (`Application\Services\PostSpeakers`, con las reglas de `CharacterRules`): nadie escribe como un personaje ajeno, retirado o atado a otra categoría, ni con los personajes apagados para él (422 `character_unavailable`). Al editar, el mensaje conserva su personaje aunque se haya retirado después; cambiarlo se comprueba como al publicar. La edición de la moderación nunca cambia el personaje. Las versiones del mensaje guardan con qué personaje habló cada una.
- **Retirar en vez de borrar**: un personaje con mensajes (o con versiones de mensajes) no lo borra su dueño: se retira, nadie escribe ya como él y sus mensajes lo siguen mostrando, con «Retirado». Su dueño puede recuperarlo, salvo que lo retirara la moderación.
- **Moderación**: quien modera el foro, o la categoría a la que está atado el personaje, puede editar su nombre, descripción y retrato (nunca su categoría), retirarlo (sin que su dueño pueda recuperarlo) y borrarlo aunque tenga mensajes, con una casilla de confirmación; entonces sus mensajes muestran la cuenta y su retrato deja de contar como uso. Lo hace desde el menú «Moderar» del mensaje. Cada edición, retirada, recuperación y borrado de la moderación queda en el historial de moderación con el nombre del personaje (`character_edited`, `character_retired`, `character_restored`, `character_deleted`); lo que hace el dueño con los suyos, no.
- **Quién puede tenerlos**: ajuste «¿Quién puede tener personajes?»: nadie, cualquier cuenta con sesión (por defecto) o solo con `forum:characters.use`. Quien está suspendido en el foro no los crea ni escribe como ellos. Su dueño siempre puede verlos, retirarlos y borrarlos.
- **Anonimización**: un personaje con mensajes conserva el nombre, salvo que sea el de la persona («Personaje sin nombre»), y pierde la descripción y el retrato. Ver [Cuentas anonimizadas, desactivadas y restauradas](#cuentas-anonimizadas-desactivadas-y-restauradas).

## Mensajes privados

Desde la 2.0.0 (forum#177, core ≥ 3.100) los mensajes privados son los del core: `/mensajes`, sus avisos, sus bloqueos, sus denuncias y su tiempo real (`docs/modules/messaging.md` del core). El foro no guarda conversaciones ni bloqueos propios.

- **«Escribir un mensaje privado»**: cada mensaje presentado lleva `messageUrl` (`PrivateMessageLinks`), el enlace del core para empezar una conversación con su autor (`MessagingLinksInterface::startUrlsFor()`, una pregunta por página). Es `null` cuando el core dice que no: sin sesión, si el sitio no permite conversaciones libres, si hay un bloqueo, si quien mira no puede ver el perfil del autor o mientras se impersona. Lo llevan la página del tema, las novedades y la conversación de las fichas. La suspensión del foro no cuenta.
- **«Ignorar»** en la tarjeta del autor: es el bloqueo del core (`UserBlocksInterface::blockedAmong()` para saber el estado y sus rutas para cambiarlo, por dirección de perfil). Se gestiona en la pestaña «Mensajes» de Ajustes de la cuenta.
- **Moderación**: las denuncias de mensajes privados son del core (*Comunicación → Mensajes denunciados*, `messages.moderate`). `forum:forum.moderate` no las ve, y la suspensión del foro no impide escribir mensajes privados: para eso está «Retirar los mensajes privados» del core.
- **Direcciones antiguas**: `/foro/conversaciones` y `/foro/conversaciones/*` responden 301 a `/mensajes`, y `/foro/bloqueos` a `/perfil?tab=mensajes`, sea cual sea el acceso al foro. Así no se rompen los enlaces de correos antiguos.
- **Actualizar desde la 1.x**: las conversaciones del foro no se migran. Antes de instalar la 2.0.0 en un sitio con datos se pasa, con el sitio en mantenimiento y la cola vacía, un script SQL fuera del repo que copia los bloqueos a los del core y borra los avisos, preferencias y silencios de la categoría `forum.conversations`, las filas del historial de moderación sobre privados y el contenido de las tablas. La migración `2026_12_14_000001_drop_forum_private_conversations` borra después las tablas `forum_conversations`, `forum_conversation_participants`, `forum_conversation_messages`, `forum_conversation_starts`, `forum_conversation_reports` y `forum_user_blocks`.

## Cuentas anonimizadas, desactivadas y restauradas

Lo que el foro guarda de una persona lo exporta y lo borra el core a través de cinco fuentes de datos personales (`registerPersonalDataSources()`, contrato en `docs/modules/personal-data.md` del core). Están en `Infrastructure/PersonalData`:

| Fuente | Qué cubre | Al borrar |
|---|---|---|
| `forum.posts` | Temas y mensajes, versiones anteriores, tiradas, imágenes y el nombre que lleve la ficha de una publicación incrustada | Lo que leen los demás se queda, sin su nombre. Lo que no lee nadie se vacía o se borra |
| `forum.characters` | Personajes y retratos | Los que tienen mensajes se quedan sin descripción ni retrato, retirados y bloqueados. El resto se borra |
| `forum.activity` | «Me gusta», seguimientos, marcas de lectura y preferencias | Se borra |
| `forum.reports` | Denuncias que hizo y las que recibieron sus mensajes | Las suyas se borran si están resueltas. Las abiertas siguen, sin decir de quién son ni su comentario. Las recibidas pierden el comentario, y las que estén abiertas, en la tarea diaria cuando se resuelvan. Cuánto se guardan se dice en general, sin fecha por denuncia, para no revelar que ya está resuelta |
| `forum.moderation` | Título, suspensiones, lo que el historial dice de ella y de qué decisiones se le avisó | El título y de qué se le avisó se borran. Las suspensiones y el historial se quedan sin sus textos hasta que pasa su plazo. La copia dice hasta cuándo se guarda cada cosa, o que no hay fecha de fin o no se puede saber (`ModerationKept`) |

- **Los mensajes que se quedan** (`PostsEraser`) son parte de conversaciones ajenas. Se muestran con el nombre anónimo de la web, y también las menciones y las citas. De su texto, del título de sus temas y de las citas que otros hicieron de sus mensajes solo se quitan su dirección de correo y su nombre completo (de dos palabras o más), cambiados por «[dato retirado]». Cuentan palabras enteras, sin mirar mayúsculas ni acentos (salvo un nombre de unas 170 letras o más, en el que cuentan los acentos, y el nombre público, solo tal como está escrito, y también el de la cuenta cuando son iguales, porque puede ser una expresión corriente). Una dirección web que los lleve dentro, codificados o no, se quita entera, y también el enlace o la imagen de otro sitio que apunte a ella. Lo que escribieron otros, también quien se llame igual, no se toca.
- **Lo que no se ve desaparece**: los mensajes pendientes de aprobación se borran, y los ocultos, los borrados y todas las versiones anteriores se vacían. Un tema oculto entero cuenta igual: se vacían los mensajes de la persona que haya en él y, si el tema es suyo, pasa a llamarse «Título retirado». La numeración no cambia. Lo que la moderación oculta, renombra o lleva a un tema oculto después de anonimizar la cuenta es decisión suya y no se toca (`HiddenByModeration` mira la fecha en el historial de moderación y en `forum_post_redirects`. Sin fila, cuenta como anterior).
- **La copia de los datos** (`PostsExport`) lleva sus mensajes con sus versiones, tiradas e imágenes. De los demás no lleva nada: una cita ajena sale como «[cita de otra persona]», una mención como «[persona mencionada]», y un tema que ya no puede leer, solo con su número. No dice si alguien denunció sus mensajes, ni el texto de los motivos del historial que no se le comunicaron (solo si había uno).
- **Lo borrado no vuelve**: quien escribe en el foro comprueba, con la fila de la cuenta tomada (`AccountHoldsInterface`), que no se haya anonimizado mientras tanto. Los repositorios guardan solo lo que ha cambiado, y `FreshBody` vuelve a componer citas y menciones en ese momento. Una cita que ya estaba se compara con lo que hay guardado entonces, no con lo que decía al abrir el editor. El historial copia siempre el tema como está una vez bloqueado, nunca como se leyó antes, y cada acción de moderación toma antes que nada las cuentas del autor del tema y del mensaje: así espera a un borrado en marcha en vez de colarse entre sus pasos. Un formulario abierto antes (editar un mensaje o renombrar un tema de una cuenta anonimizada) responde 409, y cambiar el nombre de un personaje suyo, también. `eraseFor()` solo toca la base de datos: las imágenes se sueltan después de confirmar, porque el core también lo ejecuta para una vista previa que deshace.
- **Cuentas anonimizadas antes** (`forum:clean-erased-accounts`, cada día a las 04:25): aplica las mismas fuentes, en el orden del core (por su clave), a las cuentas anonimizadas de las que todavía quede algo, sin tocar lo que se haya escrito sobre ellas después. Con todo limpio no hace nada.
- **Cuenta del sistema**: es un bot del core y nunca se anonimiza.
- **Desactivar y restaurar**: el foro no guarda nada del estado. Quien tiene la cuenta desactivada (o anonimizada) cuenta como «impedida» (`ForumSuspensions::isBarred()`): no escribe, no da «me gusta», no denuncia, no modera, no usa personajes y no recibe avisos. Sus mensajes siguen visibles. Al restaurarla vuelve todo, salvo los personajes que retiró la moderación.
- **Cambio de nombre o avatar**: no hace falta nada. Los nombres se leen al pintar y no hay cachés. La única copia es el texto plano de los mensajes que mencionan a alguien, que dice lo que era verdad al escribirlo (como una cita).
- **Cuentas anonimizadas antes de esta versión**: el foro ya no conoce su nombre ni su correo, así que no puede quitarlos de los mensajes que siguen a la vista.
- **Denuncias abiertas**: el comentario sobre un mensaje de la persona espera a que la denuncia se resuelva.
- **Lo que no se detecta**: lo que otras personas escribieron a mano sobre ella, una cita de otra cita (al citar se copia el texto plano, así que el nombre que la persona escribió se queda en el mensaje de quien cita a quien la citó, forum#239), un nombre público de una sola palabra (tampoco como autor de una publicación que incrustó, que puede ser de otra persona), un apodo o un teléfono dentro de un mensaje que se queda. Si escribió el nombre de otra persona que contiene el suyo («Ana Pérez García» para Ana Pérez), queda «[dato retirado] García». Para eso está «Vaciar para siempre» ([Moderación](#moderación)) o editar el mensaje.
- **Copias que no son del foro**: las que el foro guardó de imágenes de otros sitios las comparten todos los mensajes que ponen la misma dirección, así que se quedan. Los avisos de la campana y los resúmenes por correo de otras personas son del core, que borra los que causó la cuenta. El foro borra además los de cada mensaje que el borrado vacía o vuelve a escribir, los de cada mensaje suyo con versiones anteriores, los de un personaje que se llama como ella y los que llevan un título suyo que la nombraba.
- **Bloqueos** (forum#202): primero la cuenta y después lo del foro, cada clase de fila de una vez y por id.
  - Abrir el diálogo de baja ensaya el borrado entero y lo deshace, así que los temas se toman lo menos posible (`PostsEraser`, `TextRewriter`). Los textos nuevos se preparan antes. Con los temas tomados, por bloques de 500, solo se comprueba que nada ha cambiado y se escribe. Lo que cambió entre medias se vuelve a preparar, y las versiones anteriores que se guardaron entre medias se piden otra vez. Lo preparado tiene un solo tope de 24 MB para todo (`PreparedRoom`): lo que no cabe se calcula al escribirlo. Se prepara antes lo ajeno, porque hace falta para saber qué cambia: un tema en el que solo se cita a la persona, sin nombrarla, no se toma. Con más de 24 MB de textos ajenos por cambiar no se sabe de los que quedan, y sus temas se toman por si acaso, también los de versiones anteriores que citan a cualquier otra persona.
  - Lo que se guarda por bloques (`WritesTogether`) avisa al buscador, a los logros y a la biblioteca de medios al confirmarse, fila a fila como siempre. En una vista previa no avisa a nadie.
  - El historial de moderación se toma entero antes de cambiar ninguna fila (`ModerationPersonalDataSource::hold()`), porque dos borrados comparten las del mensaje de uno en el tema del otro.
  - Unir o borrar un tema, borrar una categoría y la purga diaria se llevan filas de otras personas (seguimientos, lecturas, "me gusta", denuncias, mensajes pendientes, versiones, personajes). Toman antes esas cuentas (`AccountHoldsInterface::holdEverybodyIn()`, `holdEverybodyOf()`), así que esperan a un borrado en marcha sin tener nada tomado. Si alguien empieza a seguir el tema justo entonces, PostgreSQL puede cancelar una de las dos operaciones.
  - Separar un tema espera a la cuenta de quien escribió el primer mensaje que sale, porque el tema nuevo queda a su nombre con un título que puede nombrarla. Si queda borrada mientras se espera, responde 409 (`title_changed`): el diálogo vacía el título, dice por qué junto al campo y conserva la categoría y el motivo. Un título que la moderación escribe cuando la cuenta ya está borrada es texto escrito a mano, como el de cualquier tema: el diálogo se abre vacío, así que no devuelve nada guardado. Al resto no lo espera: no copia seguimientos ni lecturas de una cuenta borrada, y se salta cualquiera que otra operación tenga tomada en ese instante, que solo se encuentra el tema nuevo sin leer y sin seguir.
  - La poda del historial de moderación toma por id lo que va a borrar (`ModerationPruner`).
  - Falta un cruce que depende del core: un borrado toca los avisos antes que los temas, y ocultar un mensaje al revés (core#1366). PostgreSQL cancela una de las dos operaciones, que hay que repetir.
  - Ocultar un mensaje espera mientras el core envía un resumen diario que lo lleva (core#1377).
- `tests/Integration/Persistence/AccountDataCoverageTest.php` falla si hay una tabla o una columna sin decidir en `tests/Support/ErasedTables.php`.

### Política de privacidad

Lo que la política de privacidad del sitio dice del foro está en `src/Infrastructure/Legal/ForumPolicyPieces.php` (contrato del core `docs/modules/privacy-policy-pieces.md`), solo en castellano y sin `lang/`. **Si cambia qué datos se guardan, cuánto tiempo o quién los ve, hay que repasar ese texto en el mismo cambio.** `tests/Feature/Legal/PrivacyPolicyPiecesTest.php` compara sus frases con lo que hace el código.

## Acceso al foro

El ajuste *Acceso al foro* (`access`) decide quién ve el foro en el sitio: **Solo vista previa** (por defecto; también para un valor que no se reconoce) o **Abierto a todo el sitio**. Lo decide una sola regla, `ForumVisibility::isVisibleTo()`: abierto, cuentan las reglas de cada categoría; en vista previa, solo quien tiene `forum:forum.preview` (la administración lo tiene siempre). Para el resto, también quien modera el foro, el foro no existe:

- Todas las rutas de `/foro` (páginas, JSON, novedades, subidas) responden 404 (`EnsureForumIsVisible`).
- `CategoryAccessPolicy::canView()` / `canWrite()` y la lectura de temas dicen que no, así que el buscador del sitio, los canales en tiempo real del tema y de la categoría, la conversación de las fichas y los anuncios de temas nuevos (que exigen que un invitado lea la categoría) se quedan sin nada. El canal de la cuenta también se niega.
- Ningún aviso sale (`shouldSend()` de cada uno) y sus categorías de correo no aparecen en Ajustes de la cuenta (audiencia).
- La web recibe `forumVisible` (prop compartida): las pestañas «Foro» y «Personajes» de Ajustes de la cuenta la usan como `visibleKey`, y la conversación de las fichas y el aviso del menú no piden nada.
- Las guías del sitio exigen la capacidad `forum.visible`.
- La sección y los contadores del perfil público no se dibujan.
- El enlace «Foro» del menú (`ForumMenuLink`) pasa a visibilidad por permiso con `forum:forum.preview` y, al abrir el foro, recupera la visibilidad que tenía (guardada en el ajuste `forum_menu_link_before_preview`). Se aplica al guardar los ajustes y al habilitar o actualizar el módulo, así que un sitio que ya tenía el foro lo deja en vista previa con esta versión. Un enlace nuevo nace con la visibilidad del acceso.

El panel no cambia: categorías, moderación y ajustes siguen con sus permisos. Los temas automáticos de las publicaciones se siguen creando, ocultos hasta que se abra el foro. La suite del módulo arranca con el foro abierto (`FORUM_ACCESS_DEFAULT=open` en su `phpunit.xml`).

## Permisos

Ninguno se concede solo: cada asociación los da a los roles que cree en el editor de roles. La administración los tiene todos.

| Permiso | Para qué sirve |
|---|---|
| `forum:forum.moderate` | Moderar todo el foro, también desde el panel, y borrar temas |
| `forum:forum.preview` | Ver el foro mientras su acceso está en «Solo vista previa» |
| `forum:categories.manage` | Gestionar las categorías y quién ve y escribe en cada una |
| `forum:settings.manage` | Cambiar los ajustes del foro |
| `forum:posts.upload_images` | Subir imágenes a los mensajes |
| `forum:posts.external_images` | Poner imágenes de los sitios permitidos en los ajustes |
| `forum:characters.use` | Tener personajes y escribir como ellos, cuando el ajuste lo pide |

## Panel

- **Categorías del foro**: en *Comunicación* (hueco 30), con `forum:categories.manage`. Se ordenan arrastrando las filas. Las que dependen de un módulo que falta salen marcadas y no se ofrecen como madre ni como destino (ver [Depende de otros módulos](#depende-de-otros-módulos)). Al borrar una categoría con temas, hay que elegir antes a qué categoría pasan, y marcar una casilla para confirmarlo. En la sección *Moderación* se eligen sus roles moderadores, su aprobación previa y si es de solo lectura.
- **Moderación del foro**: en *Comunicación* (hueco 35), con `forum:forum.moderate`. El número del menú suma denuncias abiertas y mensajes pendientes. Cuatro pestañas (`?pestana=`):
  - *Denuncias*: las abiertas, lo más antiguo primero. «Ocultar el mensaje» a la vista; en el menú ⋯, «Ver detalles», «Abrir en el foro», «Resolver sin acción» y «Resolver como editado».
  - *Pendientes*: lo que espera aprobación, lo más antiguo primero. «Aprobar» a la vista; en el menú ⋯, «Ver detalles», «Abrir en el foro» y «Rechazar», que pide un motivo opcional y marcar una casilla.
  - *Suspensiones*: las que están en vigor primero, con «Levantar». La acción «Suspender» de la cabecera elige a la persona, el motivo y la duración (1, 3, 7, 30 o 90 días, o sin fecha de fin).
  - *Historial*: el historial de moderación, lo más nuevo primero, con filtro por acción. Solo se lee, y lo antiguo se borra solo.
  - Las tablas caben en todos los anchos: las columnas secundarias aparecen desde el ancho en que caben y «Ver detalles» muestra las ocultas.
- **Actividad del foro**: widget del escritorio con los temas y mensajes de los últimos 30 días, las denuncias pendientes y lo pendiente de aprobación (enlaza a la moderación). Solo con `forum:forum.moderate`.
- **Ajustes**: en *Sistema → Configuración → Foro* (hueco 125 del clúster), con el permiso `forum:settings.manage`. Cuántos temas y mensajes se muestran por página (de 10 a 100; 20 por defecto), las categorías cuyos temas nuevos se anuncian en los canales del sitio (solo las que se leen sin sesión; ninguna por defecto), cuántos mensajes puede publicar una persona por minuto (de 1 a 60; 6 por defecto), cuántos temas puede abrir por hora (de 1 a 60; 5 por defecto) y las imágenes: formatos (los cuatro por defecto), peso máximo (4096 KB), lado máximo (2000 px), imágenes por mensaje (10), subidas por hora y persona (30, también las de otros sitios) y los sitios de los que se pueden poner imágenes (`imgur.com`; sin ninguno, no se puede). En *Incrustaciones*, los servicios activos (todos por defecto) y la categoría de cookies de cada uno (`marketing` por defecto). También quién puede tener personajes (nadie, cualquier cuenta con sesión o solo con permiso; cualquier cuenta por defecto).

## Guías de ayuda

El módulo trae sus guías para la base de conocimiento del core (`resources/knowledge/es/site` y `panel`, ids `forum.site.*` y `forum.panel.*`; formato en `docs/modules/knowledge-guides.md` del core). Las del sitio van en las categorías `community`, `events-and-games` y `campaigns`; las del panel, en `content`.

| Guía | Quién la ve |
|------|-------------|
| `forum.site.overview`, `writing`, `notices`, `play-by-post`, `dice` (los mensajes privados los explica `core.site.private-messages`) | Cualquier cuenta |
| `forum.site.images` | Con `forum:posts.upload_images` |
| `forum.site.external-images` | Con `forum:posts.external_images` |
| `forum.site.embeds` | Mientras algún servicio de incrustación esté activo (`forum.embeds_enabled`) |
| `forum.site.characters` | Quien puede tener personajes según el ajuste y el permiso (`forum.uses_characters`) |
| `forum.site.table-topics` | Solo con una fuente de mesas (`forum.offers_game_tables`) |
| `forum.site.campaign-spaces` | Solo con una fuente de campañas (`forum.offers_campaigns`) |
| `forum.site.moderating` | Quien modera algo en el foro (`forum.moderates`) |
| `forum.panel.categories` | Con `forum:categories.manage` |
| `forum.panel.permissions` | Con `roles.create` o `roles.update` |
| `forum.panel.moderation` | Quien modera todo el foro (`forum.moderates_forum`) |
| `forum.panel.settings` | Con `forum:settings.manage` |

- **Capacidades** (`Infrastructure/Knowledge`, registradas en `registerKnowledgeCapabilities()`): cada una reutiliza la regla que decide la cosa misma. `forum.offers_game_tables` y `forum.offers_campaigns` preguntan a `PublicationAvailability` (la misma regla que oculta «Mesas», «Campañas» y los espacios), así que una guía sobre otro módulo desaparece cuando su fuente deja de ofrecerse, sin nombrar nunca ese módulo, y fallan cerrado como ella. `forum.moderates` cuenta quien modera todo el foro o al menos una categoría que puede leer (y nunca a quien está suspendido); `forum.moderates_forum` es la regla de la página de moderación del panel. Una guía sobre algo que depende de otro módulo o de un permiso va aparte: las condiciones de una guía no se pueden aplicar a una sección.
- **Ayuda contextual**: `knowledgeGuideAction()` al final de las cabeceras de la lista, el formulario y la edición de categorías, de la página de moderación y de la de ajustes; `HelpLink` junto al título del foro (`forum.site.overview`) y en el pie del editor (`forum.site.writing`). `KnowledgeGuidesTest` comprueba el lint, que cada botón apunta a una guía del módulo y la visibilidad con y sin fuentes de mesas y campañas y con y sin permiso de moderación.

## Actualizar a la versión con el bot

Requiere el core 3.94.0 o superior. La cuenta del sistema que ya existía pasa a ser el bot `forum.publisher`, con el mismo id, cuando corre la reconciliación de publicaciones del módulo (al habilitar o actualizar el módulo y la reconciliación diaria) o en la primera sincronización de una mesa, campaña o evento publicados, lo que ocurra antes. Un administrador puede provocarla al momento con `php artisan forum:sync-publications`. Donde esté instalado el módulo de logros, conviene lanzar `php artisan achievements:recalculate` después, para que se recalcule sin esa cuenta.

## Desarrollo

Tests del módulo desde `src/` del core:

```bash
XDEBUG_MODE=off vendor/bin/phpunit -c modules/forum/phpunit.xml
```
