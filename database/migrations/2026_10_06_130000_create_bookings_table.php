<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every stay Sobi knows about: booked on Sobi, entered by an admin, or
     * pulled in from Hospitable (Airbnb, Vrbo and the rest). Dates follow the
     * hotel convention, so check_out is the morning the guest leaves and that
     * night is free for the next guest.
     */
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->uuid('property_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('source', 20);
            $table->uuid('hospitable_reservation_id')->nullable()->unique();
            $table->string('platform', 30)->nullable();

            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedSmallInteger('adults')->default(1);
            $table->unsignedSmallInteger('children')->default(0);
            $table->unsignedSmallInteger('infants')->default(0);
            $table->unsignedSmallInteger('pets')->default(0);

            $table->string('guest_name')->nullable();
            $table->string('guest_email')->nullable();
            $table->string('guest_phone', 50)->nullable();
            $table->string('guest_locale', 5)->default('en');
            $table->text('trip_reason')->nullable();
            $table->json('notify_emails')->nullable();

            $table->string('status', 20);
            $table->string('acceptance', 10)->default('auto');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->nullable();

            // Money is kept in cents, the same unit Hospitable and Stripe use.
            $table->string('currency', 3)->default('USD');
            $table->unsignedInteger('subtotal')->default(0);
            $table->unsignedInteger('fees_total')->default(0);
            $table->unsignedInteger('discount_total')->default(0);
            $table->unsignedInteger('total')->default(0);
            $table->json('price_breakdown')->nullable();

            $table->timestamps();

            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
            $table->index(['property_id', 'check_in', 'check_out']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
