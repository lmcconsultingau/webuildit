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
        Schema::table('enquiries', function (Blueprint $table): void {
            $table->string('stage')->default('awaiting_us');
            $table->dateTime('verified_at')->nullable();
            $table->string('email_lookup', 64)->nullable()->index();
            $table->dateTime('deadline_at')->nullable()->index();
            $table->dateTime('remind_at')->nullable()->index();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('prune_photos_at')->nullable()->index();
            $table->boolean('unread')->default(false);
            $table->longText('conversation')->nullable();
            $table->foreignId('pending_change_id')->nullable()->unique()->constrained('booking_requests')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table): void {
            $table->dropForeign(['pending_change_id']);
            $table->dropUnique(['pending_change_id']);
            foreach (['email_lookup', 'deadline_at', 'remind_at', 'prune_photos_at'] as $column) {
                $table->dropIndex([$column]);
            }
            $table->dropColumn(['stage', 'verified_at', 'email_lookup', 'deadline_at', 'remind_at',
                'resolved_at', 'prune_photos_at', 'unread', 'conversation', 'pending_change_id']);
        });
    }
};
