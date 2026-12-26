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
        Schema::table('faculty_substitutions', function (Blueprint $table): void {
            $table->string('access_mode', 32)->default('coverage_only')->after('add_co_faculty');
            $table->boolean('delegated_grade_encoding')->default(false)->after('access_mode');
            $table->foreignId('teaching_assignment_id')
                ->nullable()
                ->after('delegated_grade_encoding')
                ->constrained('class_offering_teaching_assignments')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('faculty_substitutions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('teaching_assignment_id');
            $table->dropColumn(['access_mode', 'delegated_grade_encoding']);
        });
    }
};
