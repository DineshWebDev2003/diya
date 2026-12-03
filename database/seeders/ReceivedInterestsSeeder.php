<?php

namespace Database\Seeders;

use App\Models\Interest;
use App\Models\User;
use Illuminate\Database\Seeder;

class ReceivedInterestsSeeder extends Seeder
{
    public function run(): void
    {
        $target = User::whereRaw('LOWER(email) = ?', ['dinesh.mahi.dev@gmail.com'])->first();

        if (!$target) {
            $this->command?->warn('Test user dinesh.mahi.dev@gmail.com not found. Run GoogleTestUserSeeder first.');
            return;
        }

        $senders = User::where('role', 'member')
            ->where('id', '!=', $target->id)
            ->whereHas('profile')
            ->when($target->gender === 'male', fn($q) => $q->where('gender', 'female'))
            ->inRandomOrder()
            ->take(3)
            ->get();

        foreach ($senders as $sender) {
            Interest::firstOrCreate(
                ['sender_id' => $sender->id, 'receiver_id' => $target->id],
                ['status' => 'pending']
            );
        }

        $this->command?->info(
            'Seeded ' . $senders->count() . ' pending received interests for ' . $target->email . '.'
        );
    }
}
