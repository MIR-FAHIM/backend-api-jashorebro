<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRoleBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_01_000001_assign_user_role_to_existing_accounts.php');
        $migration->up();
    }

    public function test_role_less_accounts_get_the_user_role_and_staff_are_untouched(): void
    {
        // Simulate the live data: no "user" role yet, customers without any role.
        Role::where('name', 'user')->delete();
        $customers = User::factory()->count(3)->create();
        $deleted = User::factory()->create();
        $deleted->delete();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']));

        $this->runBackfill();
        $this->runBackfill(); // safe to run again

        $userRole = Role::where('name', 'user')->sole();
        foreach ([...$customers, $deleted] as $user) {
            $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_id' => $userRole->id]);
        }
        $this->assertDatabaseMissing('user_roles', ['user_id' => $admin->id, 'role_id' => $userRole->id]);
        // Count pivot rows directly: the relation hides the soft-deleted account.
        $this->assertDatabaseCount('user_roles', 5); // 4 customers + the admin's own role
    }

    public function test_existing_user_role_is_reused(): void
    {
        $existing = Role::firstOrCreate(['name' => 'user'], ['display_name' => 'User']);
        $customer = User::factory()->create();

        $this->runBackfill();

        $this->assertSame(1, Role::where('name', 'user')->count());
        $this->assertDatabaseHas('user_roles', ['user_id' => $customer->id, 'role_id' => $existing->id]);
    }
}
