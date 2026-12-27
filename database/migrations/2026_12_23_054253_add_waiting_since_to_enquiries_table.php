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
        Schema::table('enquiries', function (Blueprint $table): void {
            $table->dateTime('waiting_since')->nullable();
        });

        $open = DB::table('enquiries')->whereIn('stage', ['awaiting_us', 'awaiting_customer'])
            ->whereNotNull('conversation')->select('id', 'stage', 'verified_at', 'conversation');
        foreach ($open->lazyById(100) as $enquiry) {
            $messages = json_decode(Crypt::decryptString($enquiry->conversation), true, flags: JSON_THROW_ON_ERROR);
            $sender = $enquiry->stage === 'awaiting_us' ? 'customer' : 'business';
            $since = null;
            foreach (array_reverse($messages) as $message) {
                if ($message['from'] !== $sender) {
                    break;
                }
                $since = Carbon::parse($message['date'])->utc();
            }
            if ($since && (! $enquiry->verified_at || $since->gt($enquiry->verified_at))) {
                DB::table('enquiries')->where('id', $enquiry->id)->update(['waiting_since' => $since]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table): void {
            $table->dropColumn('waiting_since');
        });
    }
};
