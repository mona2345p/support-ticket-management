<?php

namespace Database\Seeders;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoDataSeeder extends Seeder
{
    private const ADMIN_EMAIL = 'admin@demo.test';

    private const SUPERVISOR_EMAIL = 'supervisor@demo.test';

    private const AGENT_EMAIL = 'agent@demo.test';

    private const CUSTOMER_EMAIL = 'customer@demo.test';

    public function run(): void
    {
        $this->call([
            RolePermissionSeeder::class,
            DepartmentSeeder::class,
            DemoUserSeeder::class,
        ]);

        $admin = $this->demoUser(self::ADMIN_EMAIL, 'Admin');
        $supervisor = $this->demoUser(self::SUPERVISOR_EMAIL, 'Supervisor');
        $agent = $this->demoUser(self::AGENT_EMAIL, 'Agent');
        $customerUser = $this->demoUser(self::CUSTOMER_EMAIL, 'Customer');

        $customerSupport = $this->department(DepartmentSeeder::CUSTOMER_SUPPORT);
        $technicalSupport = $this->department(DepartmentSeeder::TECHNICAL_SUPPORT);
        $billing = $this->department(DepartmentSeeder::BILLING);

        $this->ensureDepartmentMembership($supervisor, [$customerSupport, $technicalSupport]);
        $this->ensureDepartmentMembership($agent, [$customerSupport, $technicalSupport]);

        $demoCustomer = Customer::withoutGlobalScopes()
            ->where('contact_identity', self::CUSTOMER_EMAIL)
            ->firstOrFail();

        $this->ensureAgentCanBeAssigned($agent, $customerSupport);

        $this->seedTicket(
            key: 'demo-admin-new-unassigned',
            attributes: [
                'title' => 'Demo: New account setup question',
                'description' => 'Admin-created demo ticket for an active customer awaiting triage.',
                'customer_id' => $demoCustomer->id,
                'department_id' => $customerSupport->id,
                'status' => TicketStatus::New,
                'priority' => TicketPriority::Low,
                'assignee_user_id' => null,
                'due_date' => now()->addDays(5)->toDateString(),
                'created_by_user_id' => $admin->id,
                'version' => 0,
            ],
        );

        $this->seedTicket(
            key: 'demo-supervisor-in-progress-assigned',
            attributes: [
                'title' => 'Demo: Login issue under investigation',
                'description' => 'Supervisor-created demo ticket assigned to the demo agent in the same department.',
                'customer_id' => $demoCustomer->id,
                'department_id' => $technicalSupport->id,
                'status' => TicketStatus::InProgress,
                'priority' => TicketPriority::High,
                'assignee_user_id' => $agent->id,
                'due_date' => now()->addDays(2)->toDateString(),
                'created_by_user_id' => $supervisor->id,
                'version' => 0,
            ],
        );

        $this->seedTicket(
            key: 'demo-agent-pending-response-unassigned',
            attributes: [
                'title' => 'Demo: Billing clarification requested',
                'description' => 'Agent-created demo ticket left unassigned for supervisor review.',
                'customer_id' => $demoCustomer->id,
                'department_id' => $billing->id,
                'status' => TicketStatus::PendingResponse,
                'priority' => TicketPriority::Medium,
                'assignee_user_id' => null,
                'due_date' => now()->addDays(7)->toDateString(),
                'created_by_user_id' => $agent->id,
                'version' => 0,
            ],
        );

        $this->seedTicket(
            key: 'demo-customer-resolved-assigned',
            attributes: [
                'title' => 'Demo: Password reset completed',
                'description' => 'Customer-submitted demo ticket resolved by the assigned demo agent.',
                'customer_id' => $demoCustomer->id,
                'department_id' => $customerSupport->id,
                'status' => TicketStatus::Resolved,
                'priority' => TicketPriority::Urgent,
                'assignee_user_id' => $agent->id,
                'due_date' => now()->addDay()->toDateString(),
                'created_by_user_id' => $customerUser->id,
                'version' => 0,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedTicket(string $key, array $attributes): void
    {
        $ticket = Ticket::withoutGlobalScopes()
            ->where('title', $attributes['title'])
            ->where('customer_id', $attributes['customer_id'])
            ->where('department_id', $attributes['department_id'])
            ->where('created_by_user_id', $attributes['created_by_user_id'])
            ->first();

        if (! $ticket instanceof Ticket) {
            $ticket = new Ticket;
        }

        $ticket->forceFill($attributes)->save();
    }

    private function ensureAgentCanBeAssigned(User $agent, Department $department): void
    {
        if (! $agent->active || ! $agent->hasRole('Agent') || ! $agent->departments()->whereKey($department->id)->exists()) {
            throw new \RuntimeException('Demo agent must be active, have Agent role, and belong to the assigned department.');
        }
    }

    /**
     * @param  array<int, Department>  $departments
     */
    private function ensureDepartmentMembership(User $user, array $departments): void
    {
        $ids = collect($departments)->map(fn (Department $department): int => (int) $department->id)->all();
        $user->departments()->syncWithoutDetaching($ids);
    }

    private function demoUser(string $email, string $role): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();

        if (! $user->active || ! $user->hasRole($role)) {
            throw new \RuntimeException("Demo user {$email} must be active and have the {$role} role.");
        }

        return $user;
    }

    private function department(string $name): Department
    {
        return Department::query()->where('name', $name)->firstOrFail();
    }
}
