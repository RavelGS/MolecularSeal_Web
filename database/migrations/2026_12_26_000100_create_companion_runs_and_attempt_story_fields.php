<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->unsignedSmallInteger('story_ending_page')->nullable()->after('ending_page');
            $table->json('decision_log')->nullable()->after('story_ending_page');
        });

        Schema::create('companion_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assignment_id')->nullable()->constrained('assignments')->nullOnDelete();
            $table->foreignUuid('attempt_id')->nullable()->constrained('attempts')->nullOnDelete();
            $table->string('edition', 32)->default('ms60-fk-r1');
            $table->string('series', 4)->nullable();
            $table->unsignedTinyInteger('current_step')->default(0);
            $table->unsignedSmallInteger('current_page')->default(4);
            $table->string('phase', 24)->default('read');
            $table->json('state_json');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
            $table->index(['user_id', 'assignment_id']);
            $table->index(['user_id', 'attempt_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companion_runs');
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropColumn(['story_ending_page', 'decision_log']);
        });
    }
};
