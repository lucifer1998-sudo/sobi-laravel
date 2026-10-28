<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each listing's taxes for direct bookings, read from Hospitable
     * (hospitable:sync-taxes). Bookings keep their own copy in the price
     * breakdown, so a rate changing later never changes a booking.
     */
    public function up(): void
    {
        Schema::create('property_taxes', function (Blueprint $table) {
            $table->id();
            $table->uuid('property_id');
            $table->string('hospitable_id', 64);
            $table->string('name');
            $table->string('jurisdictional_name');
            $table->string('tax_type', 30);
            // State, City, Special...: with the place in jurisdictional_name, this names the line guests see.
            $table->string('jurisdiction_type', 30);
            // A fraction, 0.057 for 5.7%.
            $table->decimal('rate', 8, 6);
            // Hospitable's names for what the tax covers: nightly-rate, cleaning-fees...
            $table->json('subjects');
            $table->unsignedSmallInteger('max_nights')->nullable();
            $table->timestamps();

            $table->foreign('property_id')->references('id')->on('properties')->cascadeOnDelete();
            $table->unique(['property_id', 'hospitable_id']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedInteger('tax_total')->default(0)->after('discount_total');
        });

        Schema::table('payments', function (Blueprint $table) {
            // What Stripe kept for processing the payment, read when a refund is worked out.
            $table->unsignedInteger('stripe_fee')->nullable()->after('stripe_payment_intent_id');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('stripe_fee');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('tax_total');
        });

        Schema::dropIfExists('property_taxes');
    }
};
