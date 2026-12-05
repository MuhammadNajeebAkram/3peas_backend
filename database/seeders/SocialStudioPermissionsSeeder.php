<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class SocialStudioPermissionsSeeder extends Seeder
{
    public const PERMISSIONS = [
        'social-studio.view',
        'social-studio.create',
        'social-studio.update',
        'social-studio.approve',
        'social-studio.schedule',
        'social-studio.publish',
        'social-studio.accounts.manage',
    ];

    public function run(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name])->id;
        }

        Role::firstOrCreate(['name' => 'super_admin'])
            ->permissions()
            ->syncWithoutDetaching($ids);
    }
}
