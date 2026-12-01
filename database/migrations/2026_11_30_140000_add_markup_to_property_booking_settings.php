<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A percentage added to the listing's nightly prices (and so its monthly
     * rent) for guests, e.g. the client's fee on a property they manage for
     * someone else. Guests only ever see the raised price.
     */
    public function up(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->decimal('markup_percent', 5, 2)->default(0)->after('acceptance_mode');
        });
    }

    public function down(): void
    {
        Schema::table('property_booking_settings', function (Blueprint $table) {
            $table->dropColumn('markup_percent');
        });
    }
};
