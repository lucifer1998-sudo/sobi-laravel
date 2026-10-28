<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The create migration was later edited to include this column, so a
        // fresh database already has it. Databases that ran both are unaffected.
        if (Schema::hasColumn('property_reviews', 'platform')) {
            return;
        }

        Schema::table('property_reviews', function (Blueprint $table) {
            $table->string('platform', 50)->nullable()->after('reviewed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('property_reviews', function (Blueprint $table) {
            $table->dropColumn('platform');
        });
    }
};
