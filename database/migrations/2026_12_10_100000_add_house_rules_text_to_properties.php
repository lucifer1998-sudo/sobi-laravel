<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staff written house rules, shown on the listing page. Hospitable doesn't
     * send this, so the property sync leaves it alone. Spanish and French go
     * in property_translations, like the description.
     */
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->text('house_rules_text')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropColumn('house_rules_text');
        });
    }
};
