<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The code the channel shows the guest and the host (Airbnb's
     * "HMPF5Z44ZF", Vrbo's reservation number), which is what staff search
     * for. Sobi's own reference stays the key for Sobi and admin bookings.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('platform_code', 64)->nullable()->after('platform');
            $table->index('platform_code');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['platform_code']);
            $table->dropColumn('platform_code');
        });
    }
};
