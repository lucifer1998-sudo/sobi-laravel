<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zelle details per listing (recipient, handle, note), replacing the one set
 * that used to live in Settings, Payments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->json('zelle_details')->nullable()->after('payment_methods');
        });
    }

    public function down(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->dropColumn('zelle_details');
        });
    }
};
