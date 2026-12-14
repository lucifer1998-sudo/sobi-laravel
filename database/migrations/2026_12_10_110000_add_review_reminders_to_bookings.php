<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The review request goes an hour after check-out, then a reminder at 24
     * hours and a last one at 72 hours, unless the guest has reviewed by then.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('review_reminder_sent_at')->nullable()->after('review_requested_at');
            $table->timestamp('review_final_sent_at')->nullable()->after('review_reminder_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['review_reminder_sent_at', 'review_final_sent_at']);
        });
    }
};
