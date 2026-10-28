<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stays of 30 nights or more have their own cleaning, pet and extra guest
     * fees, each charged once per stay or with every month's rent.
     */
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->unsignedInteger('long_cleaning_fee')->default(0)->after('moving_costs');
            $table->string('long_cleaning_fee_mode', 20)->default('per_stay')->after('long_cleaning_fee');
            $table->unsignedInteger('long_pet_fee')->default(0)->after('long_cleaning_fee_mode');
            $table->string('long_pet_fee_mode', 20)->default('per_pet_per_month')->after('long_pet_fee');
            $table->unsignedInteger('long_extra_guest_fee')->default(0)->after('long_pet_fee_mode');
            $table->string('long_extra_guest_fee_mode', 20)->default('per_guest_per_month')->after('long_extra_guest_fee');
            $table->unsignedSmallInteger('long_extra_guest_threshold')->nullable()->after('long_extra_guest_fee_mode');
        });
    }

    public function down(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->dropColumn([
                'long_cleaning_fee', 'long_cleaning_fee_mode',
                'long_pet_fee', 'long_pet_fee_mode',
                'long_extra_guest_fee', 'long_extra_guest_fee_mode', 'long_extra_guest_threshold',
            ]);
        });
    }
};
