<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ID verification and what happens when it doesn't arrive in time.
     *
     * Refunds are done by staff in the Stripe dashboard, not by Sobi. Sobi
     * only works out what is owed (refund_due: paid less the non-refundable
     * percentage) and records when staff say it has been done.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('verification_requested_at')->nullable()->after('verified_at');
            $table->timestamp('verification_submitted_at')->nullable()->after('verification_requested_at');
            $table->unsignedInteger('refund_due')->nullable()->after('total');
            $table->timestamp('refunded_at')->nullable()->after('refund_due');
            $table->timestamp('deposit_refunded_at')->nullable()->after('refunded_at');
        });

        Schema::create('booking_verification_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->string('original_name');
            $table->string('path');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_verification_documents');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['verification_requested_at', 'verification_submitted_at', 'refund_due', 'refunded_at', 'deposit_refunded_at']);
        });
    }
};
