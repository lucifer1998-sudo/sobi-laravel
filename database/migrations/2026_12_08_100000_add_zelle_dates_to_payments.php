<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the guest chose Zelle for a payment, and when they said they had
     * sent it. Staff still confirm the money arrived by marking it paid.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('zelle_chosen_at')->nullable()->after('paid_at');
            $table->timestamp('zelle_sent_at')->nullable()->after('zelle_chosen_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['zelle_chosen_at', 'zelle_sent_at']);
        });
    }
};
