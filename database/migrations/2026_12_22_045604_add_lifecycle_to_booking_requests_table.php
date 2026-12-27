<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->string('stage')->default('awaiting_review');
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('change_requested_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->unsignedSmallInteger('refund_amount')->nullable();
            $table->string('refund_status')->nullable();
            $table->dateTime('final_paid_at')->nullable();
        });

        DB::table('booking_requests')->where('status', 'paid')->update(['stage' => 'confirmed']);
        DB::table('booking_requests')->where('status', 'pending')->update(['stage' => 'awaiting_deposit']);
        DB::table('booking_requests')->whereIn('status', ['expired', 'failed'])->update(['stage' => 'expired']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->dropColumn([
                'stage', 'approved_at', 'change_requested_at', 'cancelled_by',
                'cancellation_reason', 'refund_amount', 'refund_status', 'final_paid_at',
            ]);
        });
    }
};
