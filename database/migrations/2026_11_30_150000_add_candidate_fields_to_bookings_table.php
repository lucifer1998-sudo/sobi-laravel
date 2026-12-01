<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Long stays are applications first: the dates stay open until an
     * approved candidate pays. approval_expires_at is when an approval lapses
     * unpaid; payment_hold_until holds the dates for the few minutes an
     * approved candidate is paying, so two can't pay for the same nights.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('approval_expires_at')->nullable()->after('accepted_at');
            $table->timestamp('payment_hold_until')->nullable()->after('approval_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['approval_expires_at', 'payment_hold_until']);
        });
    }
};
