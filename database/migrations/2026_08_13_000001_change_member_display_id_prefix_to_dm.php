<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('member_profiles')
            ->where('display_id', 'like', 'UK%')
            ->update([
                'display_id' => DB::raw("CONCAT('DM', SUBSTRING(display_id, 3))"),
            ]);
    }

    public function down(): void
    {
        DB::table('member_profiles')
            ->where('display_id', 'like', 'DM%')
            ->update([
                'display_id' => DB::raw("CONCAT('UK', SUBSTRING(display_id, 3))"),
            ]);
    }
};
