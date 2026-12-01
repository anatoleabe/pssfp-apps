<?php

declare(strict_types=1);

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Lot 15e (spec module-4-lot15e-releves-acma, §5.4) : délivrer les relevés de notes d'après l'archive ACMA, réservé
 * à l'administrateur (décision du chef de projet du 01/12/2026 : « seul l'administrateur produit les relevés »).
 * Sans relancer RolePermissionSeeder en prod. Liste figée.
 */
return new class extends Migration
{
    private const DROITS = [
        'archives.documents_delivrer' => ['super_admin', 'admin'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::DROITS as $permission => $roles) {
            Permission::findOrCreate($permission, 'web');
            Role::query()->where('guard_name', 'web')->whereIn('name', $roles)->get()->each(fn (Role $r) => $r->givePermissionTo($permission));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('guard_name', 'web')->whereIn('name', array_keys(self::DROITS))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
