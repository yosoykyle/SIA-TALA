<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('published_timetable_versions', function (Blueprint $table): void {
            $table->unsignedBigInteger('schedule_run_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('published_timetable_versions')->whereNull('schedule_run_id')->exists()) {
            throw new RuntimeException('Cannot restore required schedule_run_id while externally arranged zero-meeting published timetable versions exist.');
        }

        Schema::table('published_timetable_versions', function (Blueprint $table): void {
            $table->unsignedBigInteger('schedule_run_id')->nullable(false)->change();
        });
    }
};
