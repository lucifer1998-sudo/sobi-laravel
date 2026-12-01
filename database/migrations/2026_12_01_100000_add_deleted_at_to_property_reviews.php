<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff can delete reviews that came from Hospitable. They are kept as
 * deleted rather than removed, so the next sync doesn't bring them back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_reviews', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('property_reviews', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
