<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Private messages moved to the core (forum#177): the forum's own conversations, their reports,
 * the limit of new ones per day and the blocks behind «Ignorar» go. A site with data runs its
 * cleanup first (blocks copied to the core, notices and preferences of the old category deleted),
 * so these tables are empty by then. Children before parents, for the foreign keys.
 *
 * There is no way back: the 2.0.0 code has nothing that reads them, and rolling the module back
 * runs the migration that created them, whose own down() drops them if they exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('forum_conversation_reports');
        Schema::dropIfExists('forum_user_blocks');
        Schema::dropIfExists('forum_conversation_starts');
        Schema::dropIfExists('forum_conversation_messages');
        Schema::dropIfExists('forum_conversation_participants');
        Schema::dropIfExists('forum_conversations');
    }

    public function down(): void
    {
        // Nothing to bring back: see the class comment
    }
};
