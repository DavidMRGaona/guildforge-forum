<?php

declare(strict_types=1);

// What people read in the copy of their data, and what an erasure leaves in place of theirs (forum#184)
return [
    'removed' => '[dato retirado]',

    'values' => [
        'none' => 'Ninguno',
        'yes' => 'Sí',
        'no' => 'No',
    ],

    'places' => [
        'discussion' => 'Tema nº :number: :title',
        'discussion_number' => 'Tema nº :number',
        'unknown_discussion' => 'Tema sin número',
        'unknown_category' => 'Categoría que ya no puedes ver',
        'post' => ':place, mensaje nº :number',
    ],

    'posts' => [
        'label' => 'Temas y mensajes del foro',
        'category' => 'Los temas y mensajes que has escrito, con sus versiones anteriores, imágenes y tiradas de dados',
        'purpose' => 'Que participes en las conversaciones del foro. Al borrar tus datos, lo que leen los demás se queda sin tu nombre para no dejar huecos en sus conversaciones',
        'discussions_record' => 'Temas que has empezado',
        'removed_title' => 'Título retirado',
        'others_quote' => '[cita de otra persona]',
        'mention' => '[persona mencionada]',
        'fields' => [
            'written_at' => 'Escrito el',
            'status' => 'Estado',
            'text' => 'Texto',
            'character' => 'Como personaje',
            'images' => 'Imágenes',
            'edited_at' => 'Editado el',
            'edited_by_moderation' => 'Lo editó la moderación',
            'hidden_reason' => 'Motivo por el que se ocultó',
            'earlier_version' => 'Versión anterior, del :date',
        ],
        'statuses' => [
            'visible' => 'A la vista',
            'hidden' => 'Oculto por la moderación',
            'pending' => 'Pendiente de aprobación',
            'deleted' => 'Borrado por ti',
        ],
    ],

    'characters' => [
        'label' => 'Personajes del foro',
        'category' => 'Tus personajes, con su nombre, descripción y retrato',
        'purpose' => 'Que escribas en el foro como uno de tus personajes',
        'record' => 'Personaje :name',
        'unnamed' => 'Personaje sin nombre',
        'fields' => [
            'description' => 'Descripción',
            'portrait' => 'Retrato',
            'created_at' => 'Creado el',
            'retired_at' => 'Retirado el',
        ],
    ],

    'activity' => [
        'label' => 'Actividad y preferencias del foro',
        'category' => 'Los "me gusta" que has dado, lo que sigues, hasta dónde has leído y tus preferencias',
        'purpose' => 'Enseñarte lo que no has leído y avisarte de lo que sigues',
        'auto_follow' => 'Seguir los temas en los que escribes',
        'read_through' => 'Hasta el mensaje nº :number, el :date',
        'levels' => [
            'following' => 'Lo sigues desde el :date',
            'normal' => 'Dejaste de seguirlo el :date',
        ],
        'records' => [
            'likes' => 'Mensajes que te gustan',
            'followed_discussions' => 'Temas que sigues',
            'read_discussions' => 'Temas que has leído',
            'followed_categories' => 'Categorías que sigues',
            'read_categories' => 'Categorías que marcaste como leídas',
            'preferences' => 'Preferencias del foro',
        ],
    ],

    'period' => [
        'days' => '{1} :count día|[2,*] :count días',
        'years' => '{1} :count año|[2,*] :count años',
    ],

    'reports' => [
        'label' => 'Denuncias del foro',
        'made' => 'Las denuncias que has hecho, con su motivo y tu comentario',
        'made_purpose' => 'Que la moderación revise los mensajes denunciados',
        'received' => 'Las denuncias que otras personas hayan hecho de tus mensajes',
        'received_purpose' => 'Que la moderación revise los mensajes denunciados. No salen en tu copia, ni siquiera si las hay, para proteger a quien denuncia',
        'kept' => [
            'until' => 'Una denuncia se guarda hasta que se resuelve, y después :period más',
            'no_end' => 'Las denuncias se guardan sin fecha de fin',
            'unknown' => 'Ahora mismo no se puede saber cuánto se guardan las denuncias',
        ],
        'record' => 'Denuncia que hiciste',
        'fields' => [
            'reason' => 'Motivo',
            'note' => 'Tu comentario',
            'created_at' => 'Fecha',
        ],
    ],

    'moderation' => [
        'label' => 'Moderación del foro',
        'category' => 'Tus suspensiones, tu título y lo que la moderación ha hecho con tus temas, mensajes y personajes',
        'purpose' => 'Mantener la convivencia en el foro y poder revisar las decisiones de la moderación. Los motivos que no se te comunicaron no salen en tu copia, porque pueden nombrar a otras personas',
        'told_purpose' => 'Saber a quién avisar si algo que se ocultó vuelve a verse',
        'done' => 'Lo que has hecho al moderar el foro',
        'done_purpose' => 'Saber quién tomó cada decisión de moderación',
        'removed_reason' => 'Motivo retirado',
        'removed_details' => 'Textos retirados al anonimizar la cuenta',
        'no_end' => 'Sin fecha de fin',
        'happened' => ':action, el :date',
        'other_action' => 'Otra acción',
        'told' => 'Te llegó el aviso',
        'told_reason' => 'Motivo: :reason',
        'with_reason' => 'Con un motivo escrito',
        'without_reason' => 'Sin motivo escrito',
        'done_by_you' => 'Lo hiciste tú',
        'kept' => [
            'until' => 'Se guarda hasta el :day',
            'no_end' => 'Se guarda sin fecha de fin',
            'unknown' => 'Ahora mismo no se puede saber hasta cuándo se guarda',
            'suspended' => 'Se guarda mientras la suspensión siga en vigor, y después :period más',
            'hidden' => 'Se guarda hasta el :day, o más tiempo mientras siga oculto',
        ],
        'records' => [
            'title' => 'Tu título en el foro',
            'suspension' => 'Suspensión en el foro',
            'told' => 'Avisos que te llegaron de la moderación',
            'about_you' => 'Decisiones sobre tus temas, mensajes y personajes',
            'done_by_you' => 'Lo que hiciste al moderar',
        ],
        'fields' => [
            'title' => 'Título',
            'since' => 'Desde el',
            'reason' => 'Motivo',
            'starts_at' => 'Desde el',
            'ends_at' => 'Hasta el',
            'lifted_at' => 'Levantada el',
            'kept' => 'Conservación',
        ],
    ],
];
