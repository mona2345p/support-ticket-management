<?php

namespace Database\Seeders;

use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoUserSeeder extends Seeder
{
    private const PASSWORD_ENV = 'DEMO_PASSWORD';

    private const ADMIN_EMAIL = 'admin@demo.test';

    private const SUPERVISOR_EMAIL = 'supervisor@demo.test';

    private const AGENT_EMAIL = 'agent@demo.test';

    private const CUSTOMER_EMAIL = 'customer@demo.test';

    public function run(): void
    {
        $password = env(self::PASSWORD_ENV);

        if (! is_string($password) || $password === '') {
            throw new \RuntimeException('DEMO_PASSWORD must be set before running demo seeders.');
        }

        $admin = $this->demoUser('Demo Admin', self::ADMIN_EMAIL, 'Admin', $password);
        $supervisor = $this->demoUser('Demo Supervisor', self::SUPERVISOR_EMAIL, 'Supervisor', $password);
        $agent = $this->demoUser('Demo Agent', self::AGENT_EMAIL, 'Agent', $password);
        $customerUser = $this->demoUser('Demo Customer', self::CUSTOMER_EMAIL, 'Customer', $password);

        $customerSupport = Department::firstOrCreate(['name' => DepartmentSeeder::CUSTOMER_SUPPORT]);
        $technicalSupport = Department::firstOrCreate(['name' => DepartmentSeeder::TECHNICAL_SUPPORT]);

        $supervisor->departments()->sync([$customerSupport->id, $technicalSupport->id]);
        $agent->departments()->sync([$customerSupport->id, $technicalSupport->id]);

        $customer = Customer::withoutGlobalScopes()->updateOrCreate(
            ['contact_identity' => self::CUSTOMER_EMAIL],
            [
                'name' => 'Demo Customer',
                'contact_details' => ['email' => self::CUSTOMER_EMAIL],
            ]
        );

        $account = CustomerAccount::firstOrNew(['user_id' => $customerUser->id]);
        $account->customer_id = $customer->id;
        $account->status = CustomerAccountStatus::Active;
        $account->approved_by_user_id = $admin->id;
        $account->approved_at = now();
        $account->save();
    }

    private function demoUser(string $name, string $email, string $role, string $password): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->fill([
            'name' => $name,
            'password' => $password,
        ]);
        $user->email_verified_at = now();
        $user->active = true;
        $user->save();
        $user->syncRoles([$role]);

        return $user;
    }
}
