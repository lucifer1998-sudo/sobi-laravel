<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the admin bookings screen needs on top of the Stage 1 columns:
     * when a booking was accepted or cancelled and by whom, and whether it
     * reached Hospitable. hospitable_sync_status is one of
     * pending, synced, not_sent (writes switched off or property not
     * allowlisted) or failed (Hospitable refused it; see the error).
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->text('admin_notes')->nullable()->after('trip_reason');
            $table->timestamp('accepted_at')->nullable()->after('acceptance');
            $table->timestamp('cancelled_at')->nullable()->after('expires_at');
            $table->foreignId('created_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->string('hospitable_sync_status', 20)->nullable()->after('platform');
            $table->text('hospitable_sync_error')->nullable()->after('hospitable_sync_status');
        });

        Schema::table('blocked_dates', function (Blueprint $table) {
            $table->string('hospitable_sync_status', 20)->nullable()->after('hospitable_synced_at');
            $table->text('hospitable_sync_error')->nullable()->after('hospitable_sync_status');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['admin_notes', 'accepted_at', 'cancelled_at', 'hospitable_sync_status', 'hospitable_sync_error']);
        });

        Schema::table('blocked_dates', function (Blueprint $table) {
            $table->dropColumn(['hospitable_sync_status', 'hospitable_sync_error']);
        });
    }
};
