<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Guests who stayed through Sobi review their stay here, alongside the
     * Airbnb and Vrbo reviews synced from Hospitable (platform "sobi"). One
     * review per booking; review_requested_at is when the guest was asked.
     */
    public function up(): void
    {
        Schema::table('property_reviews', function (Blueprint $table) {
            $table->foreignId('booking_id')->nullable()->unique()->after('property_id')->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->after('booking_id')->constrained()->nullOnDelete();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('review_requested_at')->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('review_requested_at');
        });

        Schema::table('property_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropConstrainedForeignId('booking_id');
        });
    }
};
