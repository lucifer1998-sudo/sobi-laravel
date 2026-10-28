<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A local copy of each property's Hospitable calendar, one row per night.
     * The client manages prices, minimum stays and availability in Hospitable,
     * and Hospitable has no calendar webhook, so hospitable:sync-calendar polls
     * it into here. Prices are in cents, as Hospitable sends them.
     */
    public function up(): void
    {
        Schema::create('calendar_days', function (Blueprint $table) {
            $table->id();
            $table->uuid('property_id');
            $table->date('date');
            $table->boolean('available')->default(false);
            $table->string('status_reason', 30)->nullable();
            $table->unsignedInteger('price')->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedSmallInteger('min_stay')->default(1);
            $table->boolean('closed_for_checkin')->default(false);
            $table->boolean('closed_for_checkout')->default(false);
            $table->string('note', 512)->nullable();
            $table->timestamp('synced_at');

            $table->foreign('property_id')->references('id')->on('properties')->cascadeOnDelete();
            $table->unique(['property_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_days');
    }
};
