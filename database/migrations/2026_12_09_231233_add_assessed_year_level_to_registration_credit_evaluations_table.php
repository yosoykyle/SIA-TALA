<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_credit_evaluations', function (Blueprint $table): void {
            $table->unsignedTinyInteger('assessed_year_level')
                ->nullable()
                ->after('credited_curriculum_entry_ids');
        });
    }

    public function down(): void
    {
        Schema::table('registration_credit_evaluations', function (Blueprint $table): void {
            $table->dropColumn('assessed_year_level');
        });
    }
};
