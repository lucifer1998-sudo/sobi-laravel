<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why Hospitable closed a day: RESERVATION (a stay here, or on the parent
     * or child listing), USER (a manual block), ADVANCED_NOTICE and so on.
     * The admin calendar draws each one differently.
     */
    public function up(): void
    {
        Schema::table('calendar_days', function (Blueprint $table) {
            $table->string('status_source', 40)->nullable()->after('status_reason');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_days', function (Blueprint $table) {
            $table->dropColumn('status_source');
        });
    }
};
