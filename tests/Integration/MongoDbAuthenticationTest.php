<?php

use App\Models\MongoPermission;
use App\Models\MongoRole;
use App\Models\MongoUser;
use App\Models\User;
use Database\Seeders\OwnerSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('authenticates a MongoDB owner through Fortify and loads their permissions', function (): void {
    $uri = getenv('MONGODB_TEST_URI');

    if ($uri === false || $uri === '') {
        $this->markTestSkipped('Set MONGODB_TEST_URI to a disposable MongoDB replica set.');
    }

    config([
        'database.connections.mongodb.dsn' => $uri,
        'database.connections.mongodb.database' => 'openkos_auth_test_'.bin2hex(random_bytes(8)),
        'auth.providers.users.model' => MongoUser::class,
        'permission.models.role' => MongoRole::class,
        'permission.models.permission' => MongoPermission::class,
    ]);

    app(PermissionRegistrar::class)
        ->setRoleClass(MongoRole::class)
        ->setPermissionClass(MongoPermission::class);

    $connection = DB::connection('mongodb');

    try {
        DB::usingConnection('mongodb', function (): void {
            $this->artisan('migrate', [
                '--database' => 'mongodb',
                '--path' => 'database/migrations/mongodb',
                '--force' => true,
            ])->assertSuccessful();

            $this->seed([RoleAndPermissionSeeder::class, OwnerSeeder::class]);

            $owner = User::where('email', 'budi@openkos.com')->firstOrFail();

            expect($owner->getKey())->toBeInt()
                ->and($owner->getAllPermissions()->pluck('name')->all())->toContain('dashboard.view');

            $this->get('/')->assertOk();
            $this->get('/login')->assertOk();

            $this->post('/login', ['email' => $owner->email, 'password' => 'password'])
                ->assertRedirect('/dashboard');

            $this->assertAuthenticatedAs($owner);
            expect($owner->fresh()->last_login_at)->not->toBeNull()
                ->and(Auth::guard()->getProvider()->retrieveById($owner->getAuthIdentifier())->is($owner))->toBeTrue();

            $database = DB::connection();
            $database->table('properties')->insert(['id' => 14, 'name' => 'Harbor House', 'slug' => 'harbor-house', 'rental_mode' => 'unit']);
            $database->table('units')->insert(['id' => 22, 'property_id' => 14, 'name' => 'Suite 2', 'slug' => 'suite-2', 'status' => 'available']);
            $database->table('leases')->insert([
                'id' => 30, 'property_id' => 14, 'unit_id' => 22, 'status' => 'active',
                'rent_amount' => '300', 'currency' => 'USD', 'end_date' => now()->addDays(15),
            ]);
            $database->table('invoices')->insert([
                'id' => 33, 'lease_id' => 30, 'status' => 'partial', 'currency' => 'USD', 'total' => '300',
                'amount_paid' => '40', 'due_date' => now()->subDays(2), 'period_start' => now()->startOfMonth(),
            ]);
            $database->table('payments')->insert(['id' => 41, 'invoice_id' => 33, 'status' => 'confirmed', 'currency' => 'USD', 'amount' => '40']);
            $database->table('expenses')->insert(['id' => 46, 'property_id' => 14, 'status' => 'active', 'currency' => 'USD', 'amount' => '140', 'expense_date' => now()]);

            $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('dashboard/overview')
                ->where('stats.occupied_units', 1)
                ->where('attention.overdue_invoices.count', 1)
                ->where('attention.overdue_invoices.amounts.0.amount', '260')
                ->where('attention.leases_ending_soon', 1)
                ->where('finance.revenue_this_month.0.amount', '40')
                ->where('finance.expenses.this_month.0.amount', '140')
                ->where('units.0.active_lease_count', 1));

            $this->post('/logout')->assertRedirect();
            $this->assertGuest();

            $owner->update(['is_active' => false]);

            $this->from('/login')->post('/login', ['email' => $owner->email, 'password' => 'password'])
                ->assertSessionHasErrors('email');

            $this->assertGuest();
        });
    } finally {
        $connection->getMongoDB()->drop();
        DB::purge('mongodb');
    }
});
