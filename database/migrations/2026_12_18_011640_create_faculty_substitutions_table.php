<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('faculty_substitutions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('term_id')->constrained('terms')->cascadeOnDelete();
            $table->foreignId('published_timetable_version_id')->constrained('published_timetable_versions')->cascadeOnDelete();
            $table->foreignId('section_id')->constrained('sections')->cascadeOnDelete();
            $table->foreignId('original_faculty_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('substitute_faculty_user_id')->constrained('users')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('reason');
            $table->string('status', 24)->default('active');
            $table->boolean('add_co_faculty')->default(false);
            $table->boolean('overload_confirmed')->default(false);
            $table->timestamp('ended_early_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['term_id', 'status', 'starts_on', 'ends_on'], 'idx_fac_sub_term_status_dates');
            $table->index(['substitute_faculty_user_id', 'status'], 'idx_fac_sub_substitute_status');
            $table->index(['section_id', 'status'], 'idx_fac_sub_section_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('faculty_substitutions');
    }
};
