<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sobi's own booking rules for a listing: fees on top of Hospitable's
     * nightly price, how bookings are accepted, and the payment terms for long
     * stays. It sits beside properties rather than on it because Hospitable
     * owns the listing data and this is Sobi's.
     *
     * Money is in cents. A listing with no row uses the defaults in
     * App\Models\PropertyBookingSettings.
     */
    public function up(): void
    {
        Schema::create('property_booking_settings', function (Blueprint $table) {
            $table->id();
            $table->uuid('property_id')->unique();

            // Short stays (29 nights or fewer).
            $table->string('acceptance_mode', 10)->default('auto');
            $table->unsignedInteger('cleaning_fee')->default(0);
            $table->string('cleaning_fee_mode', 10)->default('per_stay');
            $table->unsignedInteger('pet_fee')->default(0);
            $table->string('pet_fee_mode', 10)->default('per_stay');
            $table->unsignedInteger('extra_guest_fee')->default(0);
            $table->unsignedSmallInteger('extra_guest_threshold')->nullable();

            // Long stays (30 nights or more).
            $table->unsignedInteger('application_fee')->default(0);
            $table->unsignedInteger('security_deposit')->default(0);
            $table->unsignedInteger('moving_costs')->default(0);

            // Up to three payments: [{percent, days_before_check_in}], the first
            // due at booking (days null) and the last always the remainder.
            $table->json('payment_terms')->nullable();

            $table->timestamps();

            $table->foreign('property_id')->references('id')->on('properties')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_booking_settings');
    }
};
