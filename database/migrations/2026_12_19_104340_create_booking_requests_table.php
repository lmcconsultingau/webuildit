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
        Schema::create('booking_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('details');
            $table->longText('job');
            $table->dateTime('starts_at')->nullable()->index();
            $table->unsignedSmallInteger('minutes')->nullable();
            $table->unsignedSmallInteger('labour')->nullable();
            $table->unsignedSmallInteger('travel_fee')->nullable();
            $table->string('status')->default('requested');
            $table->string('payment_method')->nullable();
            $table->string('checkout_id')->nullable()->unique();
            $table->dateTime('payment_due_at')->nullable();
            $table->dateTime('alerted_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'payment_due_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_requests');
    }
};
