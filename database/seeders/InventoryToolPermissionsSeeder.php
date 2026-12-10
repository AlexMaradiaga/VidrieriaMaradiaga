<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class InventoryToolPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        DB::transaction(function (): void {
            $view = Permission::findOrCreate('inventory.tools.view', 'web');
            $manage = Permission::findOrCreate('inventory.tools.manage', 'web');
            $assign = Permission::findOrCreate('inventory.tools.assign', 'web');

            $permissionsByRole = [
                'Administrador' => [$view, $manage, $assign],
                'Bodega' => [$view, $manage, $assign],
                'Recursos Humanos' => [$view, $assign],
            ];

            foreach ($permissionsByRole as $name => $permissions) {
                Role::query()->where('guard_name', 'web')->where('name', $name)
                    ->first()?->givePermissionTo($permissions);
            }
        });

        $registrar->forgetCachedPermissions();
    }
}
