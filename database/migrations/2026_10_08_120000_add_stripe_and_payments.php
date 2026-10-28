<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stripe payments for Sobi bookings.
     *
     * Each charge a booking needs is a payments row: the first one is paid at
     * checkout, later ones (installments, monthly rent) are "scheduled" and
     * charged by the Stage 7 job on their due date against the saved card.
     * Every charge goes through a Stripe invoice, so Stripe keeps the invoice
     * and receipt and applies the promotion code.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('stripe_customer_id', 64)->nullable()->unique()->after('avatar_url');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('stay_type', 20)->nullable()->after('acceptance');
            $table->string('stripe_payment_method_id', 64)->nullable()->after('price_breakdown');
            $table->string('stripe_promotion_code_id', 64)->nullable()->after('stripe_payment_method_id');
            $table->string('stripe_coupon_id', 64)->nullable()->after('stripe_promotion_code_id');
            $table->boolean('save_card')->default(false)->after('stripe_coupon_id');
            $table->timestamp('terms_accepted_at')->nullable()->after('save_card');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            // first (paid at checkout), installment or rent.
            $table->string('kind', 20);
            // pending, paid, failed, scheduled, cancelled.
            $table->string('status', 20);
            $table->date('due_date')->nullable();
            $table->unsignedInteger('amount');
            $table->unsignedInteger('discount')->default(0);
            $table->json('items')->nullable();
            $table->string('stripe_invoice_id', 64)->nullable()->unique();
            $table->string('stripe_payment_intent_id', 64)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();

            $table->index(['status', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['stay_type', 'stripe_payment_method_id', 'stripe_promotion_code_id', 'stripe_coupon_id', 'save_card', 'terms_accepted_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['stripe_customer_id']);
            $table->dropColumn('stripe_customer_id');
        });
    }
};
