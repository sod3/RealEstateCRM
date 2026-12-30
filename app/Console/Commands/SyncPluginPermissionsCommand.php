<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenKOS\Platform\Permission\PermissionRegistry;
use Spatie\Permission\PermissionRegistrar;

class SyncPluginPermissionsCommand extends Command
{
    protected $signature = 'platform:permissions:sync';

    protected $description = 'Create permissions declared by enabled plugins.';

    public function handle(PermissionRegistry $registry): int
    {
        $guard = config('auth.defaults.guard', 'web');
        $permissionModel = app(PermissionRegistrar::class)->getPermissionClass();

        foreach (array_keys($registry->all()) as $name) {
            $permissionModel::findOrCreate($name, $guard);
        }

        $this->info(count($registry->all()).' plugin permission(s) synced.');

        return self::SUCCESS;
    }
}
