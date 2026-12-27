<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the reply mail of `mailed_through` was left as a line for the daily digest; empty when it was sent at
 * once. It tells a line that was forgotten from one written again since, so nobody has it twice (forum#202).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_discussion_follows', static function (Blueprint $table): void {
            $table->timestamp('digest_line_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('forum_discussion_follows', static function (Blueprint $table): void {
            $table->dropColumn('digest_line_at');
        });
    }
};
