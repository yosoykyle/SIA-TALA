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
            $table->string('calculation_type', 24)->default('fixed')->after('category');
        });

        Schema::table('fee_plan_obligations', function (Blueprint $table): void {
            $table->string('allocation_mode', 24)->default('fixed')->after('amount');
            $table->decimal('percentage', 5, 2)->nullable()->after('allocation_mode');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fee_plan_obligations', function (Blueprint $table): void {
            $table->dropColumn(['allocation_mode', 'percentage']);
        });

        Schema::table('fee_plan_charges', function (Blueprint $table): void {
            $table->dropColumn('calculation_type');
        });
    }
};
