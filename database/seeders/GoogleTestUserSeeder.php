<?php

namespace Database\Seeders;

use App\Models\MemberProfile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class GoogleTestUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = 'dinesh.mahi.dev@gmail.com';
        $dob = '1994-06-15';

        $userData = [
            'name' => 'Dinesh Mahi',
            'role' => 'member',
            'phone' => '+91 9876543210',
            'gender' => 'male',
            'dob' => $dob,
            'tob' => '10:30',
            'email_verified_at' => now(),
            'password' => 'Dinesh@2026',
            'credits' => 10,
            'contact_quota' => 25,
            'message_quota' => 50,
            'onboarding_step' => 99,
            'photo_visibility' => 'all',
            'profile_visibility' => 'all',
            'show_phone' => true,
            'notify_interest' => true,
            'notify_message' => true,
        ];

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user) {
            $user->update($userData);
        } else {
            $user = User::create(array_merge($userData, ['email' => $email]));
        }

        $profileData = [
            'age' => Carbon::parse($dob)->age,
            'height' => "5'9\" (175 cm)",
            'blood_group' => 'O+',
            'skin_colour' => 'Fair',
            'religion' => 'Hindu',
            'community' => 'Iyer',
            'mother_tongue' => 'Tamil',
            'city' => 'Chennai',
            'state' => 'Tamil Nadu',
            'country' => 'India',
            'profession' => 'Software Engineer',
            'education' => 'B.E. Computer Science',
            'income' => 'Rs 10-15 Lakhs',
            'marital_status' => 'Never Married',
            'photo' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=600',
            'bio' => 'I am a software engineer from Chennai who loves building things and exploring new places. Family and values matter to me, and I am looking for a kind, understanding life partner to share a beautiful journey with.',
            'premium' => true,
            'verified' => true,
            'featured' => true,
            'online' => true,
            'last_active_at' => now(),
            'smoking_status' => 'no',
            'drinking_status' => 'no',
            'disability' => 'no',
            'rasi' => 'Mithuna',
            'nakshatram' => 'Punarvasu',
        ];

        $profile = $user->profile;

        if ($profile) {
            $profile->update($profileData);
        } else {
            $seq = 10000 + $user->id;
            $displayId = 'DM00' . $seq;
            while (MemberProfile::where('display_id', $displayId)->exists()) {
                $seq++;
                $displayId = 'DM00' . $seq;
            }

            $profile = $user->profile()->create(array_merge($profileData, [
                'display_id' => $displayId,
            ]));
        }

        $profile->familyDetail()->updateOrCreate([], [
            'father' => 'Ramesh Kumar',
            'mother' => 'Lakshmi Ramesh',
            'siblings' => '1 Brother, 1 Sister',
            'family_type' => 'Nuclear',
            'family_values' => 'Traditional',
            'family_status' => 'Middle Class',
        ]);

        $profile->partnerPreference()->updateOrCreate([], [
            'age_range' => '24-30',
            'height_range' => '150-165 cm',
            'religion' => 'Hindu',
            'community' => 'Iyer, Iyengar',
            'education' => 'Graduate or above',
            'profession' => 'Any',
            'location' => 'Tamil Nadu',
            'blood_group' => 'Any',
        ]);

        $profile->gallery()->delete();
        $gallery = [
            'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=600',
            'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?w=600',
            'https://images.unsplash.com/photo-1539571696357-5a69c17a67c6?w=600',
        ];
        foreach ($gallery as $i => $url) {
            $profile->gallery()->create([
                'image_url' => $url,
                'sort_order' => $i,
            ]);
        }

        $this->command?->info("Seeded Google test user: {$email} (display ID {$profile->display_id}).");
    }
}
