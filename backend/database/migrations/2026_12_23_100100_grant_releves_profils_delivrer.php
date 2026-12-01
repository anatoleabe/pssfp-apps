<?php

declare(strict_types=1);

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Profil académique, étape 1 (spec module-4-profil-academique, P2) : une seule permission pour délivrer les relevés de
 * notes et les profils académiques, de la plateforme comme de l'archive ACMA. Par défaut l'administrateur seul ;
 * l'administrateur peut l'accorder à la scolarité depuis l'écran des rôles. Sans relancer RolePermissionSeeder en prod.
 */
return new class extends Migration
{
    private const DROITS = [
        'lmd.releves_profils_delivrer' => ['super_admin', 'admin'],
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
