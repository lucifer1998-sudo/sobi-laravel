<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Properties are imported from Hospitable once and Sobi owns their content
     * after that, so the sync no longer rewrites the row. These columns only
     * track the property's state on the Hospitable side.
     *
     * hospitable_status: active, removed (deleted in Hospitable or no longer
     * returned) or merged (merged into another property). Removed and merged
     * properties are only flagged; an admin decides what happens to them.
     */
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('hospitable_status', 20)->default('active')->after('host_user_id');
            $table->timestamp('hospitable_imported_at')->nullable()->after('hospitable_status');
            $table->timestamp('hospitable_seen_at')->nullable()->after('hospitable_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropColumn(['hospitable_status', 'hospitable_imported_at', 'hospitable_seen_at']);
        });
    }
};
