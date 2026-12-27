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
            $table->dateTime('work_running_since')->nullable();
            $table->unsignedInteger('worked_seconds')->default(0);
            $table->unsignedInteger('extra_minutes')->default(0);
            $table->dateTime('work_finished_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table): void {
            $table->dropColumn(['work_running_since', 'worked_seconds', 'extra_minutes', 'work_finished_at']);
        });
    }
};
