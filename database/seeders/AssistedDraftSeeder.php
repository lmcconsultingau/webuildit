<?php

namespace Database\Seeders;

use App\Models\AssistedDraft;
use App\Models\User;
use Illuminate\Database\Seeder;

class AssistedDraftSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::role('administrator')->firstOrFail();
        AssistedDraft::factory()->count(2)->sequence(['booking' => false], ['booking' => true])
            ->create(['administrator_id' => $admin->id]);
    }
}
