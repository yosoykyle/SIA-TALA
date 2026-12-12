<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('passkeys');

        if (Schema::hasTable('payments') && Schema::hasIndex('payments', 'payments_or_number_or_mapped_at_index')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->dropIndex('payments_or_number_or_mapped_at_index');
            });
        }

        if (Schema::hasTable('calendar_events') && Schema::hasIndex('calendar_events', 'calendar_events_room_id_index')) {
            Schema::table('calendar_events', function (Blueprint $table): void {
                $table->dropIndex('calendar_events_room_id_index');
            });
        }

        if (Schema::hasTable('course_requirements') && Schema::hasIndex('course_requirements', 'course_requirements_specification_index')) {
            Schema::table('course_requirements', function (Blueprint $table): void {
                $table->dropIndex('course_requirements_specification_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('passkeys')) {
            Schema::create('passkeys', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('name');
                $table->string('credential_id')->unique();
                $table->json('credential');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
                $table->index('user_id');
            });
        }

        if (Schema::hasTable('payments') && ! Schema::hasIndex('payments', 'payments_or_number_or_mapped_at_index')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->index(['or_number', 'or_mapped_at'], 'payments_or_number_or_mapped_at_index');
            });
        }

        if (Schema::hasTable('calendar_events') && ! Schema::hasIndex('calendar_events', 'calendar_events_room_id_index')) {
            Schema::table('calendar_events', function (Blueprint $table): void {
                $table->index('room_id', 'calendar_events_room_id_index');
            });
        }

        if (Schema::hasTable('course_requirements') && ! Schema::hasIndex('course_requirements', 'course_requirements_specification_index')) {
            Schema::table('course_requirements', function (Blueprint $table): void {
                $table->index('course_specification_id', 'course_requirements_specification_index');
            });
        }
    }
};
