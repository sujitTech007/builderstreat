<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        DB::table('users')
            ->whereNotNull('country_code')
            ->whereNotNull('phone')
            ->orderBy('id')
            ->chunkById(100, function ($users) {
                foreach ($users as $user) {
                    if (str_starts_with($user->phone, $user->country_code)) {
                        DB::table('users')
                            ->where('id', $user->id)
                            ->update(['phone' => substr($user->phone, strlen($user->country_code))]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        DB::table('users')
            ->whereNotNull('country_code')
            ->whereNotNull('phone')
            ->orderBy('id')
            ->chunkById(100, function ($users) {
                foreach ($users as $user) {
                    if (! str_starts_with($user->phone, $user->country_code)) {
                        DB::table('users')
                            ->where('id', $user->id)
                            ->update(['phone' => $user->country_code.$user->phone]);
                    }
                }
            });
    }
};
