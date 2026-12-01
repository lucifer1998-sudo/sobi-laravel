<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Monthly rent reminders (a week and three days before it is due) and the
     * charge attempts: on the due date, then again on day 3 and day 5 if it
     * failed.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedTinyInteger('attempts')->default(0)->after('failure_message');
            $table->timestamp('reminder_7_sent_at')->nullable()->after('attempts');
            $table->timestamp('reminder_3_sent_at')->nullable()->after('reminder_7_sent_at');
            $table->timestamp('overdue_3_sent_at')->nullable()->after('reminder_3_sent_at');
            $table->timestamp('overdue_5_sent_at')->nullable()->after('overdue_3_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['attempts', 'reminder_7_sent_at', 'reminder_3_sent_at', 'overdue_3_sent_at', 'overdue_5_sent_at']);
        });
    }
};
