<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cards (with Apple Pay and Google Pay) are always accepted. Each listing
     * can also take ACH bank debits, per stay length, and Zelle on long stays
     * of 60 nights or more: {short: {ach}, long: {ach, zelle}}.
     *
     * A booking remembers how its later payments are made: a card, a bank
     * account (ACH), or Zelle, which staff mark paid by hand.
     */
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->json('payment_methods')->nullable()->after('payment_terms');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('payment_method_type', 30)->nullable()->after('stripe_payment_method_id');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('payment_method_type');
        });

        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->dropColumn('payment_methods');
        });
    }
};
