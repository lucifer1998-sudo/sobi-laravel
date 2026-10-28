<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fees staff name themselves, a list for short stays and one for stays
     * of 30 nights or more. Each is
     * {id, name: {en, es, fr}, amount (cents), mode}.
     */
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->json('other_fees')->nullable()->after('extra_guest_threshold');
            $table->json('long_other_fees')->nullable()->after('long_extra_guest_threshold');
        });
    }

    public function down(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->dropColumn(['other_fees', 'long_other_fees']);
        });
    }
};
