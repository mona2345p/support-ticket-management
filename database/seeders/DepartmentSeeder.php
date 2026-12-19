<?php

namespace Database\Seeders;

use App\Models\Department;
use Illuminate\Database\Seeder;

class DepartmentSeeder extends Seeder
{
    public const CUSTOMER_SUPPORT = 'Customer Support';

    public const TECHNICAL_SUPPORT = 'Technical Support';

    public const BILLING = 'Billing';

    public function run(): void
    {
        foreach ([self::CUSTOMER_SUPPORT, self::TECHNICAL_SUPPORT, self::BILLING] as $name) {
            Department::firstOrCreate(['name' => $name]);
        }
    }
}
