<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    private const PERMISSIONS = [
        'catalogue_dossier.view',
        'catalogue_dossier.import',
        'catalogue_dossier.export',
        'catalogue_dossier.review',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $superAdmin = Role::query()->where(['name' => 'super_admin', 'guard_name' => 'web'])->first();
        $superAdmin?->givePermissionTo(self::PERMISSIONS);
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->delete();
    }
};
