<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grade_roster_id')->constrained('grade_rosters')->restrictOnDelete();
            $table->foreignId('grade_roster_row_id')->nullable()->constrained('grade_roster_rows')->nullOnDelete();
            $table->foreignId('faculty_user_id')->constrained('users')->restrictOnDelete();
            $table->string('request_type', 32);
            $table->string('current_result', 16)->nullable();
            $table->string('proposed_result', 16)->nullable();
            $table->text('reason');
            $table->timestamp('requested_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('outcome', 32)->nullable();
            $table->text('reply')->nullable();
            $table->timestamps();

            $table->index(['grade_roster_id', 'closed_at'], 'gcr_roster_open_idx');
            $table->index(['grade_roster_row_id', 'closed_at'], 'gcr_row_open_idx');
            $table->index(['request_type', 'closed_at'], 'gcr_type_open_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_change_requests');
    }
};
