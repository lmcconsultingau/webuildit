<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('quote_requests', function (Blueprint $table): void {
            $table->dateTime('stage_changed_at')->nullable();
            $table->dateTime('unanswered_since')->nullable();
        });

        $existing = DB::table('quote_requests')->whereIn('stage', ['provided', 'accepted'])
            ->whereNotNull('conversation')->select('id', 'conversation', 'versions');
        foreach ($existing->lazyById(100) as $quote) {
            $messages = json_decode(Crypt::decryptString($quote->conversation), true, flags: JSON_THROW_ON_ERROR);
            $versions = $quote->versions ? json_decode(Crypt::decryptString($quote->versions), true, flags: JSON_THROW_ON_ERROR) : [];
            $sent = last($versions)['date'] ?? null;
            $unanswered = null;
            foreach (array_reverse($messages) as $message) {
                if ($message['from'] !== 'customer' || ($sent && $message['date'] < $sent)) {
                    break;
                }
                $unanswered = Carbon::parse($message['date'])->utc();
            }
            if ($unanswered) {
                DB::table('quote_requests')->where('id', $quote->id)->update(['unanswered_since' => $unanswered]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('quote_requests', function (Blueprint $table): void {
            $table->dropColumn(['stage_changed_at', 'unanswered_since']);
        });
    }
};
