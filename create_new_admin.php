<?php
// Usage:
//   php create_new_admin.php "New Admin" "newadmin@matrimony.in" "StrongPass@123"
//   php create_new_admin.php "New Admin" "newadmin@matrimony.in" "StrongPass@123" "+919876543210"
//
// This creates a SUPER-ADMIN: users.role='admin' + spatie role 'super-admin'.
// Safe to re-run: if email exists it will RESET password + promote to admin.

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use Illuminate\Support\Facades\Hash;

$name  = $argv[1] ?? null;
$email = $argv[2] ?? null;
$plain = $argv[3] ?? null;
$phone = $argv[4] ?? null;

if (!$name || !$email || !$plain) {
    echo "Usage: php create_new_admin.php \"Name\" \"email@domain.com\" \"Password123\" [phone]\n";
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { echo "ERROR: invalid email\n"; exit(1); }
if (strlen($plain) < 8) { echo "ERROR: password min 8 chars\n"; exit(1); }

$user = User::where('email', $email)->first();

if ($user) {
    $user->update([
        'name'              => $name,
        'role'              => 'admin',
        'password'          => Hash::make($plain),
        'email_verified_at' => $user->email_verified_at ?? now(),
        'otp'               => null,
        'otp_expires_at'    => null,
    ]);
    if ($phone) $user->update(['phone' => $phone]);
    echo "EXISTS: updated user id={$user->id}\n";
} else {
    $user = User::create([
        'name'              => $name,
        'email'             => $email,
        'role'              => 'admin',
        'phone'             => $phone,
        'password'          => Hash::make($plain),
        'email_verified_at' => now(),
    ]);
    echo "CREATED: user id={$user->id}\n";
}

// Spatie super-admin (this is what gives full access in AdminController / roles UI)
$user->assignRole('super-admin');
$user->assignRole('admin'); // harmless, keeps both in sync

echo "OK: id={$user->id} email={$user->email} users.role={$user->role} spatie_roles=" . $user->getRoleNames()->implode(',') . "\n";
echo "Login with email + password on /admin\n";
