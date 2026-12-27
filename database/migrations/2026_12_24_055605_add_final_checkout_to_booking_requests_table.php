<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('booking_requests', function (Blueprint $table): void {
            $table->string('final_checkout_id')->nullable()->unique();
            $table->dateTime('final_checkout_expires_at')->nullable()->index();
            $table->dateTime('final_alerted_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table): void {
            $table->dropUnique(['final_checkout_id']);
            $table->dropIndex(['final_checkout_expires_at']);
            $table->dropColumn(['final_checkout_id', 'final_checkout_expires_at', 'final_alerted_at']);
        });
    }
};
