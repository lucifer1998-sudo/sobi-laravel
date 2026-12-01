<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The apartment condition statement for long stays. A listing has one
     * checklist (rooms and their items), built from its bedrooms and
     * bathrooms until staff change it. Each long-stay booking gets its own
     * statement the day before check-in: a copy of the checklist, the guest's
     * answers, photos and signature, then staff's countersignature and the
     * signed PDF.
     */
    public function up(): void
    {
        Schema::create('condition_statement_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('property_id')->unique();
            // [{id, type, number, name, enabled, items: [{id, name, enabled}]}]
            $table->json('rooms');
            // Blank means the default wording, in the guest's language.
            $table->text('instructions')->nullable();
            $table->text('acknowledgment')->nullable();
            $table->timestamps();

            $table->foreign('property_id')->references('id')->on('properties')->cascadeOnDelete();
        });

        Schema::create('condition_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            // The listing's checklist when the statement was made: only the
            // rooms and items switched on.
            $table->json('rooms');
            $table->text('instructions')->nullable();
            $table->text('acknowledgment')->nullable();
            // {roomId: {itemId: {status, note, photos: [path]}}}
            $table->json('answers')->nullable();
            $table->text('comments')->nullable();
            $table->date('inspection_date')->nullable();
            $table->string('guest_signature_path')->nullable();
            $table->string('staff_signature_path')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pdf_path')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('condition_statements');
        Schema::dropIfExists('condition_statement_templates');
    }
};
