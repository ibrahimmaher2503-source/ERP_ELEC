<?php

namespace Database\Seeders;

use App\Modules\Organization\Application\PermissionCatalog;
use App\Modules\Organization\Application\SyncAdministratorPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AdministratorPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $moduleLabels = [
            'M01' => 'M01 · الهيكل والصلاحيات',
            'M02' => 'M02 · المنتجات',
            'M03' => 'M03 · العملاء والموردون',
            'M04' => 'M04 · المبيعات',
            'M05' => 'M05 · المشتريات',
            'M06' => 'M06 · المخزون',
            'M07' => 'M07 · المشاريع والمناقصات',
            'M08' => 'M08 · الصيانة الميدانية',
            'M09' => 'M09 · الورش والإصلاح',
            'M10' => 'M10 · عقود الخدمة',
            'M11' => 'M11 · المقبوضات والمدفوعات',
            'M12' => 'M12 · الخزينة والبنوك',
            'M13' => 'M13 · المحاسبة المالية',
            'M15' => 'M15 · الحضور والانصراف',
        ];

        $now = now();

        foreach (PermissionCatalog::DEFINITIONS as $code => [$label, $scope]) {
            $prefix = explode('.', (string) $code, 2)[0];
            $existing = DB::table('permission_catalog')->where('code', $code)->first(['code', 'module']);

            if ($existing) {
                DB::table('permission_catalog')
                    ->where('code', $code)
                    ->update([
                        'label' => $label,
                        'scope' => $scope,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('permission_catalog')->insert([
                    'code' => $code,
                    'label' => $label,
                    'scope' => $scope,
                    'module' => $moduleLabels[$prefix] ?? $prefix,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (! DB::table('roles')->where('code', 'Administrator')->exists()) {
            DB::table('roles')->insert([
                'code' => 'Administrator',
                'name' => PermissionCatalog::ROLES['Administrator'] ?? 'مدير النظام',
                'protected' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        app(SyncAdministratorPermissions::class)->execute();
    }
}
