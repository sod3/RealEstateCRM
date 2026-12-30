<?php

use App\Models\MongoPermission;
use App\Models\MongoRole;
use App\Models\MongoUser;
use App\Models\User;
use Database\Seeders\OwnerSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

            $this->get('/login')->assertOk();

            $this->post('/login', ['email' => $owner->email, 'password' => 'password'])
                ->assertRedirect('/dashboard');

            $this->assertAuthenticatedAs($owner);
            expect($owner->fresh()->last_login_at)->not->toBeNull()
                ->and(Auth::guard()->getProvider()->retrieveById($owner->getAuthIdentifier())->is($owner))->toBeTrue();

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
