<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Role as SpatieRole;
use App\Support\PermissionRoleReconciler;
use Illuminate\Database\Seeder;

class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $ownerRole = SpatieRole::findOrCreate(Role::Owner->value);
        $ownerRole->forceFill(['label' => Role::Owner->label(), 'is_system' => true, 'is_active' => true])->saveQuietly();

        app(PermissionRoleReconciler::class)->reconcile();
    }
}
