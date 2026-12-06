<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A teacher's request to change availability after the official timetable is published.
     */
    public function up(): void
    {
        Schema::create('faculty_availability_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('term_id')->constrained()->restrictOnDelete();
            $table->foreignId('faculty_user_id')->constrained('users')->restrictOnDelete();
            $table->text('message');
            $table->timestamp('requested_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('outcome', 32)->nullable();
            $table->text('reply')->nullable();
            $table->timestamps();

            $table->index(['term_id', 'faculty_user_id', 'closed_at'], 'faculty_availability_change_open_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_availability_change_requests');
    }
};
