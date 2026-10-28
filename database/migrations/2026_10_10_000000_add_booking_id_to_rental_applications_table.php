<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stays of 30 nights or more need a rental application. The guest fills it
     * in from a link tied to their booking, so the two are joined here. Most
     * applications still arrive without a booking, from the public wizard.
     */
    public function up(): void
    {
        Schema::table('rental_applications', function (Blueprint $table) {
            $table->foreignId('booking_id')->nullable()->after('property_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rental_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booking_id');
        });
    }
};
