---
id: forum.panel.moderation
title: Moderar el foro desde el panel
summary: Denuncias, mensajes pendientes de aprobación, suspensiones e historial de moderación, en cuatro pestañas.
category: content
audience: panel
order: 170
keywords: [motivo, avisar al autor, plazo de conservación, cuánto se guarda, moderación del foro, denuncias, denunciar, aprobar, rechazar, pendientes, cuenta nueva, suspender, suspensión, levantar suspensión, historial, registro de moderación, ocultar mensaje, resolver, sin acción, editado, spam, actividad del foro]
related: [forum.site.moderating, forum.panel.categories, forum.panel.permissions, core.panel.message-reports]
conditions:
  capabilities: [forum.moderates_forum]
---
La página **Moderación del foro** (en **Comunicación**) junta lo que espera a la moderación. La ve quien tiene el permiso **Moderar todo el foro**. Quien modera solo una categoría trabaja desde el propio foro, con el menú **Moderar**.

[[action:filament.admin.pages.moderacion-del-foro|Abrir la moderación del foro]]

El número junto al nombre de la página en el menú suma las denuncias abiertas y los mensajes pendientes, y el widget **Actividad del foro** del escritorio resume los últimos 30 días.

Tiene cuatro pestañas, que quedan en la dirección de la página: un enlace puede abrir la que toca.

## Denuncias

Cada fila es un mensaje denunciado, con su autor, el tema, los **Motivos** y cuántas denuncias lleva. Quien denuncia elige entre **Spam o publicidad**, **Ofensivo o irrespetuoso**, **Fuera de tema**, **Datos personales de otra persona** y **Otro motivo**, y puede dejar un comentario.

En el menú de la fila:

- **Abrir en el foro** lleva al mensaje.
- **Ocultar el mensaje** lo oculta (pide un motivo, que lee su autor) y resuelve sus denuncias.
- **Resolver sin acción** cierra las denuncias sin tocar el mensaje.
- **Resolver como editado**, cuando ya has editado el mensaje.

Ocultar o editar un mensaje denunciado también resuelve sus denuncias. Quien escribió el mensaje no sabe quién lo denunció ni quién lo ha decidido.

## Mensajes privados

Los mensajes privados no son del foro, sino del sitio, y esta página no los modera. **Moderar todo el foro** no da acceso a sus denuncias: se resuelven en **Comunicación → Mensajes denunciados**, con el permiso del sitio para moderarlos.

Una suspensión en el foro tampoco afecta a los mensajes privados: quien está suspendido puede seguir escribiéndolos. Para dejar a alguien sin escribirlos, usa **Retirar los mensajes privados** en **Mensajes denunciados**.

## Pendientes

Los mensajes que esperan aprobación: los de quien tiene pocos mensajes en el foro, según la **Aprobación previa** de cada categoría. Si el mensaje abre un tema, se marca como **tema nuevo**.

- **Aprobar** lo publica. Si abre un tema, el tema se anuncia como cualquier otro, y su autor recibe un aviso.
- **Rechazar** lo borra para siempre, y con él el tema, si es el primer mensaje. Pide marcar "Entiendo que el mensaje se borra y que no se puede deshacer" y escribir un **Motivo**, que lee su autor.

Un tema con el primer mensaje pendiente no admite respuestas hasta que se resuelva.

## Suspensiones

La lista de quién ha estado suspendido, con su **Estado**: **En vigor**, **Terminada** o **Levantada**.

- **Suspender** (arriba, o desde el menú de un mensaje en el foro) pide la **Persona**, un **Motivo** (que ve la persona) y la **Duración**: 1, 3, 7, 30 o 90 días, o **Sin fecha de fin**. Durante la suspensión la persona puede leer, pero no escribir en el foro, dar "me gusta", denunciar ni moderar. Sus mensajes privados no cambian. Se levanta sola al terminar, sin avisar.
- **Levantar** la termina antes de tiempo, y la persona recibe un aviso.

No se puede suspender a la cuenta del foro ni a uno mismo. A quien modera todo el foro solo lo suspende la administración, y solo la administración levanta esa suspensión.

## Historial

Todo lo que hace la moderación queda registrado: fijar, cerrar, ocultar, mover, renombrar, borrar, **Mensajes separados**, **Tema unido a otro**, aprobar, rechazar, editar, resolver denuncias, suspender, levantar, y lo que se hace con los personajes de otras personas. Cada fila dice **Cuándo**, **Acción**, **Quién**, **A quién**, el **Tema** y los **Detalles**. Los filtros **Acción** y **Quién** acotan la lista. El historial no se edita ni se puede borrar a mano. Cuando se anonimiza una cuenta, sus filas se quedan con la acción y la fecha, pero sin el motivo. Si los detalles eran un título o un personaje suyo, pone "Textos retirados al anonimizar la cuenta".

Vaciar un mensaje para siempre queda como **Mensaje vaciado para siempre**, sin decir qué ponía. Los motivos y los comentarios de denuncias que había sobre ese mensaje también se quitan, y queda solo el motivo con el que se vació. Se hace desde el foro, con el menú **Moderar** del mensaje.

## Cuánto se guarda

El historial, las denuncias resueltas y las suspensiones terminadas se borran solos pasado un tiempo: 3 años, si la administración no ha elegido otro. Es el plazo **Registros internos de la administración**, en **Sistema → Configuración → Privacidad**, y solo lo cambia la administración. Si está desactivado, no se borra nada.

- **Historial**: cuenta desde la fecha de cada fila. Si un mensaje o un tema sigue oculto, la última fila que lo ocultó se queda, aunque tenga más años, para saber quién lo hizo y por qué. De un tema oculto se queda también la fila de su último cambio de título.
- **Denuncias**: cuentan desde que se resolvieron. Esta limpieza no borra nunca las abiertas.
- **Suspensiones**: cuentan desde que terminaron o se levantaron. Las que siguen en vigor no se borran nunca.

Lo que hizo la moderación sigue igual: un tema oculto, cerrado o movido no vuelve atrás porque se borre su fila, y lo puedes deshacer como siempre.

## Separar y unir temas

Se hace desde el foro, no desde esta página: mira la guía de moderar desde el foro. Quedan en el historial como **Mensajes separados** y **Tema unido a otro**.

## Avisos de moderación

- Quien modera recibe un aviso cuando alguien denuncia un mensaje que le toca revisar: por correo solo la primera denuncia de cada mensaje, y en la campana agrupadas por mensaje. Se elige en el tipo **Denuncias de mensajes** de **Avisos**, en sus Ajustes de la cuenta.
- El autor recibe aviso cuando se aprueba su mensaje o tema, y cuando se le suspende o se levanta la suspensión.
- También cuando se oculta, se borra o se rechaza algo suyo, con el **Motivo**, y cuando vuelve a verse. No puede desactivarlo. Los motivos que se escribieron antes de que existiera este aviso no se envían a nadie.

## Si algo no sale bien

- **No veo la página**: hace falta el permiso **Moderar todo el foro**, y no estar suspendido en el foro.
- **"No se ha podido hacer: puede que otra persona ya lo haya resuelto"**: recarga la lista.
- **"No se puede suspender a esta persona"**: es la cuenta del foro, eres tú, o es otra persona que modera todo el foro.
