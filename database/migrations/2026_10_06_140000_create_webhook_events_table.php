<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every webhook Hospitable sends, stored as received before anything acts
     * on it. Hospitable retries until it gets a 200, so event_id (its own
     * unique id for the payload) stops a retry being processed twice, and the
     * raw payload lets an event be replayed after a bug fix.
     */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20)->default('hospitable');
            $table->string('event_id', 64);
            $table->string('action', 64)->nullable();
            $table->json('triggers')->nullable();
            $table->json('payload');
            $table->boolean('signature_checked')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['source', 'event_id']);
            $table->index('action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
