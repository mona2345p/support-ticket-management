<?php

use App\Enums\CustomerAccountStatus;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Filament\Admin\Widgets\StaffWorkloadTable as AdminStaffWorkloadTable;
use App\Filament\Supervisor\Widgets\StaffWorkloadTable as SupervisorStaffWorkloadTable;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\TableWidget;
use Filament\Widgets\WidgetConfiguration;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeUser = function (string $roleName, bool $active = true, ?string $name = null): User {
        $attributes = ['active' => $active];

        if ($name !== null) {
            $attributes['name'] = $name;
        }

        $user = User::factory()->create($attributes);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeCustomerUser = function (
        Customer $customer,
        CustomerAccountStatus $status = CustomerAccountStatus::Active,
        bool $active = true,
    ): User {
        $user = ($this->makeUser)('Customer', $active);
        $approver = User::factory()->create(['active' => true]);

        $factory = $status === CustomerAccountStatus::Active
            ? CustomerAccount::factory()->active($approver)
            : CustomerAccount::factory()->pending();

        $factory->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user->fresh();
    };

    $this->makeTicket = function (
        Customer $customer,
        Department $department,
        ?User $assignee,
        TicketStatus $status,
        TicketPriority $priority,
        ?string $dueDate = null,
        ?User $creator = null,
    ): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => ($creator ?? User::factory()->create(['active' => true]))->id,
            'status' => $status,
            'priority' => $priority,
            'due_date' => $dueDate ?? now()->addDays(5)->toDateString(),
        ]);
    };

    $this->makeFixture = function (): array {
        $departmentOne = Department::factory()->named('Department One')->create();
        $departmentTwo = Department::factory()->named('Department Two')->create();

        $admin = ($this->makeUser)('Admin', true, 'Admin User');

        $supervisorOne = ($this->makeUser)('Supervisor', true, 'Supervisor One');
        $supervisorOne->departments()->attach($departmentOne);

        $supervisorTwo = ($this->makeUser)('Supervisor', true, 'Supervisor Two');
        $supervisorTwo->departments()->attach($departmentTwo);

        $agentAlpha = ($this->makeUser)('Agent', true, 'Agent Alpha');
        $agentAlpha->departments()->attach($departmentOne);

        $agentBeta = ($this->makeUser)('Agent', true, 'Agent Beta');
        $agentBeta->departments()->attach($departmentOne);

        $agentGamma = ($this->makeUser)('Agent', true, 'Agent Gamma');
        $agentGamma->departments()->attach($departmentTwo);

        $customerOne = Customer::factory()->create();
        $customerTwo = Customer::factory()->create();
        $customerThree = Customer::factory()->create();

        $customerUserOne = ($this->makeCustomerUser)($customerOne);
        $customerUserTwo = ($this->makeCustomerUser)($customerTwo);

        $overdue = now()->subDay()->toDateString();
        $notOverdue = now()->addDays(3)->toDateString();

        $tickets = [
            // Department One.
            'alpha_new' => ($this->makeTicket)($customerOne, $departmentOne, $agentAlpha, TicketStatus::New, TicketPriority::High, $notOverdue, $agentAlpha),
            'alpha_overdue' => ($this->makeTicket)($customerOne, $departmentOne, $agentAlpha, TicketStatus::InProgress, TicketPriority::Urgent, $overdue, $supervisorOne),
            'alpha_resolved' => ($this->makeTicket)($customerOne, $departmentOne, $agentAlpha, TicketStatus::Resolved, TicketPriority::Medium, $overdue, $agentAlpha),
            'beta_new' => ($this->makeTicket)($customerTwo, $departmentOne, $agentBeta, TicketStatus::New, TicketPriority::Low, $notOverdue, $supervisorOne),
            'unassigned_pending' => ($this->makeTicket)($customerTwo, $departmentOne, null, TicketStatus::PendingResponse, TicketPriority::High, $notOverdue, $supervisorOne),
            'unassigned_closed' => ($this->makeTicket)($customerOne, $departmentOne, null, TicketStatus::Closed, TicketPriority::Medium, $overdue, $supervisorOne),

            // Department Two.
            'gamma_new' => ($this->makeTicket)($customerTwo, $departmentTwo, $agentGamma, TicketStatus::New, TicketPriority::Urgent, $notOverdue, $supervisorTwo),
            'gamma_overdue' => ($this->makeTicket)($customerThree, $departmentTwo, $agentGamma, TicketStatus::InProgress, TicketPriority::Medium, $overdue, $supervisorTwo),
            'gamma_unassigned_new' => ($this->makeTicket)($customerThree, $departmentTwo, null, TicketStatus::New, TicketPriority::Low, $notOverdue, $supervisorTwo),
        ];

        return [
            'admin' => $admin,
            'supervisorOne' => $supervisorOne,
            'supervisorTwo' => $supervisorTwo,
            'agentAlpha' => $agentAlpha,
            'agentBeta' => $agentBeta,
            'agentGamma' => $agentGamma,
            'customerUserOne' => $customerUserOne,
            'customerUserTwo' => $customerUserTwo,
            'tickets' => $tickets,
        ];
    };

    $this->dashboard = function (string $panel, User $user): array {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));

        $this->get('/'.$panel)->assertOk();

        $html = '';

        foreach (Filament::getPanel($panel)->getWidgets() as $widget) {
            $widgetClass = $widget instanceof WidgetConfiguration ? $widget->widget : $widget;

            if (! class_exists($widgetClass)) {
                continue;
            }

            if (! is_subclass_of($widgetClass, StatsOverviewWidget::class)
                && ! is_subclass_of($widgetClass, TableWidget::class)) {
                continue;
            }

            if (! $widgetClass::canView()) {
                continue;
            }

            $html .= Livewire::test($widgetClass)->html();
        }

        return [
            'stats' => extractDashboardStats($html),
            'html' => $html,
        ];
    };

    $this->assertDashboardStat = function (array $stats, string $pattern, string $expected): void {
        $value = dashboardStatValue($stats, $pattern);

        if ($value === null) {
            throw new RuntimeException(
                "Dashboard is missing a stat matching [{$pattern}]. Rendered stats: ".json_encode($stats)
            );
        }

        expect($value)->toBe($expected);
    };
});

it('shows system-wide ticket metrics to an admin', function () {
    $fixture = ($this->makeFixture)();
    $dashboard = ($this->dashboard)('admin', $fixture['admin']);
    $stats = $dashboard['stats'];

    // Total across both departments, three customers, and every ticket.
    ($this->assertDashboardStat)($stats, '/\btotal\b/i', '9');

    // Status counts.
    ($this->assertDashboardStat)($stats, '/\bnew\b/i', '4');
    ($this->assertDashboardStat)($stats, '/in[\s-]?progress/i', '2');
    ($this->assertDashboardStat)($stats, '/pending\s*response/i', '1');
    ($this->assertDashboardStat)($stats, '/\bresolved\b/i', '1');
    ($this->assertDashboardStat)($stats, '/\bclosed\b/i', '1');

    // Derived counts and priority counts.
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '7');
    ($this->assertDashboardStat)($stats, '/\bunassigned\b/i', '3');
    ($this->assertDashboardStat)($stats, '/\boverdue\b/i', '2');
    ($this->assertDashboardStat)($stats, '/\bhigh\b/i', '2');
    ($this->assertDashboardStat)($stats, '/\burgent\b/i', '2');
    ($this->assertDashboardStat)($stats, '/\bmedium\b/i', '3');
    ($this->assertDashboardStat)($stats, '/\blow\b/i', '2');

    // Staff workload covers every department and every agent.
    expect($dashboard['html'])
        ->toContain('Agent Alpha')
        ->toContain('Agent Beta')
        ->toContain('Agent Gamma');
});

it('shows only assigned-department metrics to a supervisor', function () {
    $fixture = ($this->makeFixture)();
    $dashboard = ($this->dashboard)('supervisor', $fixture['supervisorOne']);
    $stats = $dashboard['stats'];

    // Department One only: New, In Progress, New, Pending Response are open.
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '4');

    // Only the In Progress ticket is overdue; resolved and closed tickets are excluded.
    ($this->assertDashboardStat)($stats, '/\boverdue\b/i', '1');

    // If a total is displayed it must be the department total, not the system total.
    $total = dashboardStatValue($stats, '/\btotal\b/i');

    if ($total !== null) {
        expect($total)->toBe('6');
    }

    // Workload only includes staff from the assigned department.
    expect($dashboard['html'])
        ->toContain('Agent Alpha')
        ->toContain('Agent Beta')
        ->not->toContain('Agent Gamma');
});

it('keeps separate workload rows for staff who share a name', function (string $role, string $panel, string $widget) {
    $department = Department::factory()->create();
    $customer = Customer::factory()->create();
    $viewer = ($this->makeUser)($role);
    $viewer->departments()->attach($department);
    $firstAgent = ($this->makeUser)('Agent', true, 'Sam Lee');
    $secondAgent = ($this->makeUser)('Agent', true, 'Sam Lee');
    $alphabeticallyFirstAgent = ($this->makeUser)('Agent', true, 'Amy Fox');

    $assignments = [
        [$firstAgent, TicketStatus::New, 3],
        [$firstAgent, TicketStatus::Resolved, 1],
        [$secondAgent, TicketStatus::New, 1],
        [$secondAgent, TicketStatus::Resolved, 2],
        [$secondAgent, TicketStatus::Closed, 2],
        [$alphabeticallyFirstAgent, TicketStatus::Closed, 1],
    ];

    foreach ($assignments as [$agent, $status, $count]) {
        foreach (range(1, $count) as $ticketNumber) {
            ($this->makeTicket)($customer, $department, $agent, $status, TicketPriority::Low);
        }
    }

    $this->actingAs($viewer);
    Filament::setCurrentPanel(Filament::getPanel($panel));

    $rows = Livewire::test($widget)->instance()->getTableRecords()
        ->map(fn (array $row): array => [$row['name'], $row['open'], $row['resolved'], $row['closed']])
        ->values()
        ->all();

    expect($rows)->toBe([
        ['Amy Fox', 0, 0, 1],
        ['Sam Lee', 3, 1, 0],
        ['Sam Lee', 1, 2, 2],
    ]);
})->with([
    'admin' => ['Admin', 'admin', AdminStaffWorkloadTable::class],
    'supervisor' => ['Supervisor', 'supervisor', SupervisorStaffWorkloadTable::class],
]);

it('shows only an agents own assigned ticket metrics to that agent', function () {
    $fixture = ($this->makeFixture)();
    $dashboard = ($this->dashboard)('agent', $fixture['agentAlpha']);
    $stats = $dashboard['stats'];

    ($this->assertDashboardStat)($stats, '/^assigned\b/i', '3');
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '2');
    ($this->assertDashboardStat)($stats, '/\boverdue\b/i', '1');
    ($this->assertDashboardStat)($stats, '/\bresolved\b/i', '1');

    // Another agent's ticket, unassigned tickets, and other departments must not be counted.
    $total = dashboardStatValue($stats, '/\btotal\b/i');

    if ($total !== null) {
        expect($total)->toBe('3');
    }

    expect($dashboard['html'])->not->toContain('Agent Beta');
});

it('shows only a customers own ticket metrics to that customer', function () {
    $fixture = ($this->makeFixture)();
    $dashboard = ($this->dashboard)('customer', $fixture['customerUserOne']);
    $stats = $dashboard['stats'];

    // Customer One owns New, In Progress, Resolved, and Closed tickets.
    ($this->assertDashboardStat)($stats, '/\btotal\b/i', '4');
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '2');
    ($this->assertDashboardStat)($stats, '/in[\s-]?progress/i', '1');
    ($this->assertDashboardStat)($stats, '/\bresolved\b/i', '1');
    ($this->assertDashboardStat)($stats, '/\bclosed\b/i', '1');
});

it('excludes inaccessible records from every role dashboard', function () {
    $fixture = ($this->makeFixture)();

    $admin = ($this->dashboard)('admin', $fixture['admin']);
    ($this->assertDashboardStat)($admin['stats'], '/\btotal\b/i', '9');

    $supervisor = ($this->dashboard)('supervisor', $fixture['supervisorOne']);
    // System-wide open tickets are seven; the supervisor only sees four.
    ($this->assertDashboardStat)($supervisor['stats'], '/\bopen\b/i', '4');

    $agent = ($this->dashboard)('agent', $fixture['agentAlpha']);
    // Only the three tickets assigned to this agent, not all nine.
    ($this->assertDashboardStat)($agent['stats'], '/^assigned\b/i', '3');

    $customerOne = ($this->dashboard)('customer', $fixture['customerUserOne']);
    $customerTwo = ($this->dashboard)('customer', $fixture['customerUserTwo']);

    ($this->assertDashboardStat)($customerOne['stats'], '/\btotal\b/i', '4');
    ($this->assertDashboardStat)($customerTwo['stats'], '/\btotal\b/i', '3');

    expect(dashboardStatValue($customerOne['stats'], '/\btotal\b/i'))
        ->not->toBe(dashboardStatValue($customerTwo['stats'], '/\btotal\b/i'));
});

it('denies inactive users access to dashboard metrics', function (string $role, string $panel) {
    $user = ($this->makeUser)($role, false);

    if ($role === 'Customer') {
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => Customer::factory()->create()->id,
        ]);
    }

    $this->actingAs($user);

    $this->get('/'.$panel)->assertForbidden();
})->with([
    'inactive admin' => ['Admin', 'admin'],
    'inactive supervisor' => ['Supervisor', 'supervisor'],
    'inactive agent' => ['Agent', 'agent'],
    'inactive customer' => ['Customer', 'customer'],
]);

it('denies pending customer accounts access to dashboard metrics', function () {
    $customer = Customer::factory()->create();
    $user = ($this->makeUser)('Customer', true);
    $approver = User::factory()->create(['active' => true]);

    CustomerAccount::factory()->pending()->create([
        'user_id' => $user->id,
        'customer_id' => $customer->id,
    ]);

    $this->actingAs($user);

    $this->get('/customer')->assertForbidden();
});

it('redirects roles from dashboards outside their authorization to their own', function (string $role, string $panel) {
    $user = ($this->makeUser)($role);

    $this->actingAs($user);

    $this->get('/'.$panel)->assertRedirect('/'.strtolower($role));
})->with([
    'agent to admin' => ['Agent', 'admin'],
    'admin to agent' => ['Admin', 'agent'],
    'supervisor to agent' => ['Supervisor', 'agent'],
    'supervisor to customer' => ['Supervisor', 'customer'],
]);

it('denies a Customer without an account access to staff dashboards', function () {
    $this->actingAs(($this->makeUser)('Customer'));

    $this->get('/supervisor')->assertForbidden();
});

it('shows zero counts on an empty admin dashboard without errors', function () {
    $admin = ($this->makeUser)('Admin', true, 'Admin User');
    $stats = ($this->dashboard)('admin', $admin)['stats'];

    ($this->assertDashboardStat)($stats, '/\btotal\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\bunassigned\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\boverdue\b/i', '0');
});

it('shows zero counts on an empty supervisor dashboard without errors', function () {
    $department = Department::factory()->create();
    $supervisor = ($this->makeUser)('Supervisor', true, 'Supervisor One');
    $supervisor->departments()->attach($department);

    $stats = ($this->dashboard)('supervisor', $supervisor)['stats'];

    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\boverdue\b/i', '0');

    $total = dashboardStatValue($stats, '/\btotal\b/i');

    if ($total !== null) {
        expect($total)->toBe('0');
    }
});

it('shows zero counts on an empty agent dashboard without errors', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeUser)('Agent', true, 'Agent Alpha');
    $agent->departments()->attach($department);

    $stats = ($this->dashboard)('agent', $agent)['stats'];

    ($this->assertDashboardStat)($stats, '/^assigned\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\boverdue\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\bresolved\b/i', '0');
});

it('shows zero counts on an empty customer dashboard without errors', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    $stats = ($this->dashboard)('customer', $customerUser)['stats'];

    ($this->assertDashboardStat)($stats, '/\btotal\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\bopen\b/i', '0');
    ($this->assertDashboardStat)($stats, '/in[\s-]?progress/i', '0');
    ($this->assertDashboardStat)($stats, '/\bresolved\b/i', '0');
    ($this->assertDashboardStat)($stats, '/\bclosed\b/i', '0');
});

/**
 * Extract the displayed stats overview cards (label => value) from dashboard HTML.
 *
 * @return array<string, string>
 */
function extractDashboardStats(string $html): array
{
    if (trim($html) === '') {
        return [];
    }

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    $xpath = new DOMXPath($document);
    $stats = [];

    $cards = $xpath->query(
        '//*[contains(concat(" ", normalize-space(@class), " "), " fi-wi-stats-overview-stat ")]'
    );

    foreach ($cards as $card) {
        $label = trim($xpath->evaluate(
            'string(.//*[contains(concat(" ", normalize-space(@class), " "), " fi-wi-stats-overview-stat-label ")])',
            $card
        ));
        $value = trim($xpath->evaluate(
            'string(.//*[contains(concat(" ", normalize-space(@class), " "), " fi-wi-stats-overview-stat-value ")])',
            $card
        ));

        if ($label !== '') {
            $stats[$label] = $value;
        }
    }

    return $stats;
}

/**
 * @param  array<string, string>  $stats
 */
function dashboardStatValue(array $stats, string $pattern): ?string
{
    foreach ($stats as $label => $value) {
        if (preg_match($pattern, $label) === 1) {
            return $value;
        }
    }

    return null;
}
