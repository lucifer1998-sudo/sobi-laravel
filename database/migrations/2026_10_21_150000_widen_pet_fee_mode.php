<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pet fees can be charged per pet too ("per_pet_per_night"), which no
     * longer fits in 10 characters.
     */
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->string('pet_fee_mode', 20)->default('per_stay')->change();
        });
    }

    public function down(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->string('pet_fee_mode', 10)->default('per_stay')->change();
        });
    }
};
