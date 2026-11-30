<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registration never attached a role, so customer accounts have no row in
 * user_roles. Make sure the "user" role exists (matched by name — its id
 * differs per database) and give it to every account that has no role at all.
 * Accounts that already hold a role (admin, seller, …) are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $roleId = DB::table('roles')->where('name', 'user')->value('id');
        if (! $roleId) {
            $roleId = DB::table('roles')->insertGetId([
                'name' => 'user',
                'display_name' => 'User',
                'description' => 'Registered customer account',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('users')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('user_roles')->whereColumn('user_roles.user_id', 'users.id'))
            ->select('id')
            // chunkById (not chunk): rows leave this result set as they get a role,
            // so offset paging would skip accounts.
            ->chunkById(500, function ($users) use ($roleId, $now) {
                DB::table('user_roles')->insertOrIgnore($users->map(fn ($u) => [
                    'user_id' => $u->id,
                    'role_id' => $roleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        // Data backfill only; leaving the role assignments in place is safe.
    }
};
