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
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->string('stage')->default('awaiting_review');
            $table->dateTime('verified_at')->nullable();
            $table->string('email_lookup', 64)->nullable()->index();
            $table->unsignedSmallInteger('minutes')->nullable();
            $table->unsignedSmallInteger('travel_fee')->nullable();
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('remind_at')->nullable()->index();
            $table->longText('conversation')->nullable();
            $table->longText('versions')->nullable();
            $table->text('feedback')->nullable();
            $table->foreignId('booking_request_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->dropForeign(['booking_request_id']);
            $table->dropUnique(['booking_request_id']);
            $table->dropIndex(['email_lookup']);
            $table->dropIndex(['expires_at']);
            $table->dropIndex(['remind_at']);
            $table->dropColumn([
                'stage', 'verified_at', 'email_lookup', 'minutes', 'travel_fee', 'expires_at',
                'remind_at', 'conversation', 'versions', 'feedback', 'booking_request_id',
            ]);
        });
    }
};
