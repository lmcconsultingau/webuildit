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
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->string('response_type')->nullable();
            $table->dateTime('response_due_at')->nullable()->index();
            $table->dateTime('remind_at')->nullable()->index();
            $table->dateTime('replacement_at')->nullable()->index();
            $table->text('customer_message')->nullable();
            $table->longText('activity')->nullable();
            $table->string('refund_reference')->nullable();
            $table->dateTime('refund_requested_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->dropIndex(['response_due_at']);
            $table->dropIndex(['remind_at']);
            $table->dropIndex(['replacement_at']);
            $table->dropColumn(['response_type', 'response_due_at', 'remind_at', 'replacement_at',
                'customer_message', 'activity', 'refund_reference', 'refund_requested_at']);
        });
    }
};
