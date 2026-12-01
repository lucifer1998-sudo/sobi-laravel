<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cancellation policy for short stays and one for stays of 30 nights or
     * more: {preset, rules: [{days_before, refund_percent}]}. Empty means the
     * default in config/booking.php.
     */
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->json('cancellation_policy')->nullable()->after('payment_terms');
            $table->json('long_cancellation_policy')->nullable()->after('cancellation_policy');
        });
    }

    public function down(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->dropColumn(['cancellation_policy', 'long_cancellation_policy']);
        });
    }
};
