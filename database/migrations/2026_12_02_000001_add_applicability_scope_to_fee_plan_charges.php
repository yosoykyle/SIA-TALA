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
        Schema::table('fee_plan_charges', function (Blueprint $table): void {
            $table->json('applies_to_year_levels')->nullable()->after('calculation_type');
            $table->boolean('new_entrants_only')->default(false)->after('applies_to_year_levels');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fee_plan_charges', function (Blueprint $table): void {
            $table->dropColumn(['applies_to_year_levels', 'new_entrants_only']);
        });
    }
};
