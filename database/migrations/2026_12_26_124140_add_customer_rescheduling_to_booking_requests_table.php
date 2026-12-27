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
        Schema::table('booking_requests', function (Blueprint $table): void {
            $table->dateTime('released_start_at')->nullable();
            $table->unsignedTinyInteger('customer_offers')->default(0);
        });

        DB::table('booking_requests')->where('stage', 'reschedule_requested')
            ->whereNotNull('change_requested_at')->whereNotNull('starts_at')
            ->where(fn ($query) => $query->whereNull('response_type')->orWhere('response_type', 'customer'))
            ->update([
                'released_start_at' => DB::raw('starts_at'),
                'starts_at' => null,
                'remind_at' => null,
                'customer_offers' => DB::raw('CASE WHEN replacement_at IS NULL THEN 0 ELSE 1 END'),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table): void {
            $table->dropColumn(['released_start_at', 'customer_offers']);
        });
    }
};
