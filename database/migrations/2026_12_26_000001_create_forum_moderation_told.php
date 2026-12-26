<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who was told of each moderation decision (forum#222), so that something shown again is only announced to
 * whoever knew it was hidden. Ids alone: a row goes with its entry of the log or with the account.
 *
 * The log is also asked for the last thing decided about a post, each time a notice is delivered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_moderation_told', static function (Blueprint $table): void {
            $table->uuid('entry_id');
            $table->uuid('user_id');
            $table->timestamp('created_at');

            $table->primary(['entry_id', 'user_id']);
            $table->index('user_id');
            $table->foreign('entry_id')->references('id')->on('forum_moderation_log')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('forum_moderation_log', static function (Blueprint $table): void {
            $table->index(['post_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('forum_moderation_log', static function (Blueprint $table): void {
            $table->dropIndex(['post_id', 'created_at']);
        });

        Schema::dropIfExists('forum_moderation_told');
    }
};
