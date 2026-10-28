<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set-password links in welcome emails. Kept apart from
     * password_reset_tokens so a forgot-password link (an hour) can never be
     * used as a welcome link (a week).
     */
    public function up(): void
    {
        Schema::create('welcome_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('welcome_tokens');
    }
};
