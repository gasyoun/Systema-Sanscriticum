<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buhler_cohort_release_states', function (Blueprint $table): void {
            $table->id();
            // Historical IDs survive deletion. Lifecycle bindings are cleared by the
            // database, so restoring/reusing an ID cannot revive a release.
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('group_id');
            $table->foreignId('live_course_id')->nullable()->constrained('courses')->nullOnDelete();
            $table->foreignId('live_group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->string('edition_key', 32);
            $table->unsignedSmallInteger('last_completed_chapter');
            $table->unsignedInteger('generation');
            $table->boolean('enabled')->default(false);
            $table->dateTime('confirmed_at');
            $table->string('evidence_ref', 120);
            $table->unsignedBigInteger('actor_id');
            $table->timestamps();
            // Append-only versions: one generation for each course + cohort + edition.
            $table->unique(['course_id', 'group_id', 'edition_key', 'generation'], 'buhler_cohort_release_generation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buhler_cohort_release_states');
    }
};
