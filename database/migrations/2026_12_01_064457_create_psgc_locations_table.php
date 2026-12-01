<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Philippine Standard Geographic Code reference list (PSA) for address dropdowns (#94).
 *
 * Loaded and refreshed by `php artisan tala:psgc:import`; applications keep the chosen names in their own columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psgc_locations', function (Blueprint $table) {
            $table->string('code', 9)->primary();
            $table->string('psgc_10_digit_code', 10)->nullable();
            $table->string('name', 160);
            $table->string('level', 16);
            $table->string('region_code', 9);
            $table->string('province_code', 9)->nullable();
            $table->string('city_municipality_code', 9)->nullable();
            $table->timestamps();

            $table->index(['level', 'province_code']);
            $table->index(['level', 'city_municipality_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('psgc_locations');
    }
};
