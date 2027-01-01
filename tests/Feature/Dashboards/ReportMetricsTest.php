<?php

use App\Enums\CustomerAccountStatus;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Metrics\TicketMetrics;
use Illuminate\Support\Facades\DB;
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
            'alpha_new' => ($this->makeTicket)($customerOne, $departmentOne, $agentAlpha, TicketStatus::New, TicketPriority::High, $notOverdue, $agentAlpha),
            'alpha_overdue' => ($this->makeTicket)($customerOne, $departmentOne, $agentAlpha, TicketStatus::InProgress, TicketPriority::Urgent, $overdue, $supervisorOne),
            'alpha_resolved' => ($this->makeTicket)($customerOne, $departmentOne, $agentAlpha, TicketStatus::Resolved, TicketPriority::Medium, $overdue, $agentAlpha),
            'beta_new' => ($this->makeTicket)($customerTwo, $departmentOne, $agentBeta, TicketStatus::New, TicketPriority::Low, $notOverdue, $supervisorOne),
            'unassigned_pending' => ($this->makeTicket)($customerTwo, $departmentOne, null, TicketStatus::PendingResponse, TicketPriority::High, $notOverdue, $supervisorOne),
            'unassigned_closed' => ($this->makeTicket)($customerOne, $departmentOne, null, TicketStatus::Closed, TicketPriority::Medium, $overdue, $supervisorOne),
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

    $this->metrics = function (User $user): TicketMetrics {
        $this->actingAs($user);

        return TicketMetrics::for($user);
    };
});

it('reports system-wide metrics to an admin', function () {
    $fixture = ($this->makeFixture)();
    $metrics = ($this->metrics)($fixture['admin']);

    expect($metrics->summary())->toMatchArray([
        'total' => 9,
        'open' => 7,
        'overdue' => 2,
        'unassigned' => 3,
        'resolved' => 1,
        'closed' => 1,
        'in_progress' => 2,
    ]);

    $status = $metrics->statusCounts();

    expect(reportMetricCount($status, TicketStatus::New->value))->toBe(4)
        ->and(reportMetricCount($status, TicketStatus::InProgress->value))->toBe(2)
        ->and(reportMetricCount($status, TicketStatus::PendingResponse->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Resolved->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Closed->value))->toBe(1);

    $priority = $metrics->priorityCounts();

    expect(reportMetricCount($priority, TicketPriority::Low->value))->toBe(2)
        ->and(reportMetricCount($priority, TicketPriority::Medium->value))->toBe(3)
        ->and(reportMetricCount($priority, TicketPriority::High->value))->toBe(2)
        ->and(reportMetricCount($priority, TicketPriority::Urgent->value))->toBe(2);

    $departments = $metrics->departmentCounts();

    expect(reportMetricCount($departments, 'Department One'))->toBe(6)
        ->and(reportMetricCount($departments, 'Department Two'))->toBe(3);

    $workload = $metrics->workload();

    expect(reportMetricRowCount($workload, 'Agent Alpha', 'open'))->toBe(2)
        ->and(reportMetricRowCount($workload, 'Agent Beta', 'open'))->toBe(1)
        ->and(reportMetricRowCount($workload, 'Agent Gamma', 'open'))->toBe(2);

    $performance = $metrics->performance();

    expect(reportMetricRowCount($performance, 'Agent Alpha', 'resolved'))->toBe(1)
        ->and(reportMetricRowCount($performance, 'Agent Alpha', 'closed'))->toBe(0)
        ->and(reportMetricRowCount($performance, 'Agent Beta', 'resolved'))->toBe(0)
        ->and(reportMetricRowCount($performance, 'Agent Gamma', 'resolved'))->toBe(0);
});

it('reports only assigned-department metrics to a supervisor', function () {
    $fixture = ($this->makeFixture)();
    $metrics = ($this->metrics)($fixture['supervisorOne']);

    expect($metrics->summary())->toMatchArray([
        'total' => 6,
        'open' => 4,
        'overdue' => 1,
        'unassigned' => 2,
        'resolved' => 1,
        'closed' => 1,
        'in_progress' => 1,
    ]);

    $status = $metrics->statusCounts();

    expect(reportMetricCount($status, TicketStatus::New->value))->toBe(2)
        ->and(reportMetricCount($status, TicketStatus::InProgress->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::PendingResponse->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Resolved->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Closed->value))->toBe(1);

    $priority = $metrics->priorityCounts();

    expect(reportMetricCount($priority, TicketPriority::Low->value))->toBe(1)
        ->and(reportMetricCount($priority, TicketPriority::Medium->value))->toBe(2)
        ->and(reportMetricCount($priority, TicketPriority::High->value))->toBe(2)
        ->and(reportMetricCount($priority, TicketPriority::Urgent->value))->toBe(1);

    $departments = $metrics->departmentCounts();

    expect(reportMetricCount($departments, 'Department One'))->toBe(6)
        ->and(reportMetricCount($departments, 'Department Two'))->toBe(0);

    $workload = $metrics->workload();

    expect(reportMetricRowCount($workload, 'Agent Alpha', 'open'))->toBe(2)
        ->and(reportMetricRowCount($workload, 'Agent Beta', 'open'))->toBe(1)
        ->and(reportMetricRowCount($workload, 'Agent Gamma', 'open'))->toBe(0);
});

it('reports only an agents own assigned tickets to that agent', function () {
    $fixture = ($this->makeFixture)();
    $metrics = ($this->metrics)($fixture['agentAlpha']);

    expect($metrics->summary())->toMatchArray([
        'total' => 3,
        'open' => 2,
        'overdue' => 1,
        'unassigned' => 0,
        'resolved' => 1,
        'closed' => 0,
        'in_progress' => 1,
    ]);

    $status = $metrics->statusCounts();

    expect(reportMetricCount($status, TicketStatus::New->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::InProgress->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Resolved->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::PendingResponse->value))->toBe(0)
        ->and(reportMetricCount($status, TicketStatus::Closed->value))->toBe(0);

    $priority = $metrics->priorityCounts();

    expect(reportMetricCount($priority, TicketPriority::High->value))->toBe(1)
        ->and(reportMetricCount($priority, TicketPriority::Urgent->value))->toBe(1)
        ->and(reportMetricCount($priority, TicketPriority::Medium->value))->toBe(1)
        ->and(reportMetricCount($priority, TicketPriority::Low->value))->toBe(0);

    $departments = $metrics->departmentCounts();

    expect(reportMetricCount($departments, 'Department One'))->toBe(3)
        ->and(reportMetricCount($departments, 'Department Two'))->toBe(0);

    $workload = $metrics->workload();

    expect(reportMetricRowCount($workload, 'Agent Alpha', 'open'))->toBe(2)
        ->and(reportMetricRowCount($workload, 'Agent Beta', 'open'))->toBe(0)
        ->and(reportMetricRowCount($workload, 'Agent Gamma', 'open'))->toBe(0);
});

it('reports only a customers own tickets to that customer', function () {
    $fixture = ($this->makeFixture)();
    $metrics = ($this->metrics)($fixture['customerUserOne']);

    expect($metrics->summary())->toMatchArray([
        'total' => 4,
        'open' => 2,
        'in_progress' => 1,
        'resolved' => 1,
        'closed' => 1,
    ]);

    $status = $metrics->statusCounts();

    expect(reportMetricCount($status, TicketStatus::New->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::InProgress->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Resolved->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::Closed->value))->toBe(1)
        ->and(reportMetricCount($status, TicketStatus::PendingResponse->value))->toBe(0);

    $priority = $metrics->priorityCounts();

    expect(reportMetricCount($priority, TicketPriority::High->value))->toBe(1)
        ->and(reportMetricCount($priority, TicketPriority::Urgent->value))->toBe(1)
        ->and(reportMetricCount($priority, TicketPriority::Medium->value))->toBe(2)
        ->and(reportMetricCount($priority, TicketPriority::Low->value))->toBe(0);

    $departments = $metrics->departmentCounts();

    expect(reportMetricCount($departments, 'Department One'))->toBe(4)
        ->and(reportMetricCount($departments, 'Department Two'))->toBe(0);
});

it('excludes inaccessible records from every role report grouping', function () {
    $fixture = ($this->makeFixture)();

    $supervisor = ($this->metrics)($fixture['supervisorOne']);

    expect(array_sum($supervisor->statusCounts()))->toBe(6)
        ->and(reportMetricCount($supervisor->departmentCounts(), 'Department Two'))->toBe(0)
        ->and(reportMetricRowCount($supervisor->workload(), 'Agent Gamma', 'open'))->toBe(0);

    $agent = ($this->metrics)($fixture['agentBeta']);

    expect(array_sum($agent->statusCounts()))->toBe(1)
        ->and(reportMetricCount($agent->departmentCounts(), 'Department One'))->toBe(1)
        ->and(reportMetricRowCount($agent->workload(), 'Agent Alpha', 'open'))->toBe(0);

    $customer = ($this->metrics)($fixture['customerUserTwo']);

    expect(array_sum($customer->statusCounts()))->toBe(3)
        ->and(reportMetricCount($customer->departmentCounts(), 'Department One'))->toBe(2)
        ->and(reportMetricCount($customer->departmentCounts(), 'Department Two'))->toBe(1);
});

it('loads summary, status, and priority metrics without duplicate queries', function (string $viewer, int $queryCount, int $accessLookupCount) {
    $user = ($this->makeFixture)()[$viewer]->load('roles');
    $metrics = ($this->metrics)($user);

    DB::enableQueryLog();
    $summary = $metrics->summary();
    $statusCounts = $metrics->statusCounts();
    $metrics->priorityCounts();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($summary['total'])->toBe(array_sum($statusCounts))
        ->and($queries)->toHaveCount($queryCount)
        ->and($queries->filter(fn (string $query): bool => reportMetricIsAccessLookup($query)))->toHaveCount($accessLookupCount);
})->with([
    'admin' => ['admin', 4, 0],
    'supervisor' => ['supervisorOne', 5, 1],
    'agent' => ['agentAlpha', 4, 0],
    'customer' => ['customerUserOne', 5, 1],
]);

it('loads a full supervisor report without repeating the department lookup per ticket query', function () {
    $user = ($this->makeFixture)()['supervisorOne']->load('roles');
    $metrics = ($this->metrics)($user);

    DB::enableQueryLog();
    $metrics->summary();
    $metrics->statusCounts();
    $metrics->priorityCounts();
    $metrics->departmentCounts();
    $metrics->workload();
    $metrics->performance();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // One lookup is shared by the ticket queries; the Department scope performs its own.
    expect($queries)->toHaveCount(13)
        ->and($queries->filter(fn (string $query): bool => reportMetricIsAccessLookup($query)))->toHaveCount(2);
});

it('never exposes tickets beyond the authenticated user when metrics are built for someone else', function (?string $viewer, string $subject, int $visibleTickets) {
    $fixture = ($this->makeFixture)();

    if ($viewer !== null) {
        $this->actingAs($fixture[$viewer]);
    }

    $metrics = TicketMetrics::for($fixture[$subject]);

    expect($metrics->summary()['total'])->toBe($visibleTickets)
        ->and(array_sum($metrics->statusCounts()))->toBe($visibleTickets)
        ->and(array_sum($metrics->priorityCounts()))->toBe($visibleTickets);
})->with([
    'guest with admin metrics' => [null, 'admin', 0],
    'agent with admin metrics' => ['agentAlpha', 'admin', 3],
    'customer with admin metrics' => ['customerUserOne', 'admin', 4],
    'supervisor with admin metrics' => ['supervisorOne', 'admin', 6],
    'supervisor with another departments supervisor metrics' => ['supervisorOne', 'supervisorTwo', 0],
    'agent with another agents metrics' => ['agentAlpha', 'agentBeta', 0],
    'admin with agent metrics' => ['admin', 'agentAlpha', 3],
]);

it('uses the open and overdue report metric definitions', function () {
    $department = Department::factory()->named('Department One')->create();
    $admin = ($this->makeUser)('Admin', true, 'Admin User');
    $creator = ($this->makeUser)('Supervisor', true, 'Supervisor One');
    $creator->departments()->attach($department);
    $agent = ($this->makeUser)('Agent', true, 'Agent Alpha');
    $customer = Customer::factory()->create();

    ($this->makeTicket)($customer, $department, $agent, TicketStatus::New, TicketPriority::High, now()->toDateString(), $creator);
    ($this->makeTicket)($customer, $department, $agent, TicketStatus::InProgress, TicketPriority::High, now()->subDay()->toDateString(), $creator);
    ($this->makeTicket)($customer, $department, $agent, TicketStatus::Resolved, TicketPriority::High, now()->subDay()->toDateString(), $creator);
    ($this->makeTicket)($customer, $department, $agent, TicketStatus::Closed, TicketPriority::High, now()->subDay()->toDateString(), $creator);
    ($this->makeTicket)($customer, $department, $agent, TicketStatus::PendingResponse, TicketPriority::High, now()->addDay()->toDateString(), $creator);

    $summary = ($this->metrics)($admin)->summary();

    expect($summary['total'])->toBe(5)
        ->and($summary['open'])->toBe(3)
        ->and($summary['overdue'])->toBe(1);
});

it('returns zero report values for empty datasets', function () {
    $admin = ($this->makeUser)('Admin', true, 'Admin User');
    $adminMetrics = ($this->metrics)($admin);

    expect($adminMetrics->summary())->toMatchArray([
        'total' => 0,
        'open' => 0,
        'overdue' => 0,
        'unassigned' => 0,
        'resolved' => 0,
        'closed' => 0,
        'in_progress' => 0,
    ]);

    expect(array_sum($adminMetrics->statusCounts()))->toBe(0)
        ->and(array_sum($adminMetrics->priorityCounts()))->toBe(0)
        ->and(reportMetricCount($adminMetrics->departmentCounts(), 'Department One'))->toBe(0)
        ->and(reportMetricRowCount($adminMetrics->workload(), 'Agent Alpha', 'open'))->toBe(0)
        ->and(reportMetricRowCount($adminMetrics->performance(), 'Agent Alpha', 'resolved'))->toBe(0);

    $department = Department::factory()->named('Department One')->create();

    $supervisor = ($this->makeUser)('Supervisor', true, 'Supervisor One');
    $supervisor->departments()->attach($department);

    expect(($this->metrics)($supervisor)->summary())->toMatchArray([
        'total' => 0,
        'open' => 0,
        'overdue' => 0,
        'unassigned' => 0,
        'resolved' => 0,
        'closed' => 0,
        'in_progress' => 0,
    ]);

    $agent = ($this->makeUser)('Agent', true, 'Agent Alpha');
    $agent->departments()->attach($department);

    expect(($this->metrics)($agent)->summary())->toMatchArray([
        'total' => 0,
        'open' => 0,
        'overdue' => 0,
        'unassigned' => 0,
        'resolved' => 0,
        'closed' => 0,
        'in_progress' => 0,
    ]);

    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    expect(($this->metrics)($customerUser)->summary())->toMatchArray([
        'total' => 0,
        'open' => 0,
        'overdue' => 0,
        'unassigned' => 0,
        'resolved' => 0,
        'closed' => 0,
        'in_progress' => 0,
    ]);
});

it('renders system-wide report data on the admin reports page', function () {
    $fixture = ($this->makeFixture)();
    $this->actingAs($fixture['admin']);

    $response = $this->get('/admin/reports');
    $response->assertOk();

    $text = reportPageVisibleText($response->getContent());

    expect(reportPageMetricValue($text, 'Total'))->toBe(9)
        ->and(reportPageMetricValue($text, 'Open'))->toBe(7)
        ->and(reportPageMetricValue($text, 'Overdue'))->toBe(2)
        ->and(reportPageMetricValue($text, 'Unassigned'))->toBe(3);

    expect($text)
        ->toContain('Department One')
        ->toContain('Department Two')
        ->toContain('Agent Alpha')
        ->toContain('Agent Beta')
        ->toContain('Agent Gamma');
});

it('renders only assigned-department report data on the supervisor reports page', function () {
    $fixture = ($this->makeFixture)();
    $this->actingAs($fixture['supervisorOne']);

    $response = $this->get('/supervisor/reports');
    $response->assertOk();

    $text = reportPageVisibleText($response->getContent());

    expect(reportPageMetricValue($text, 'Total'))->toBe(6)
        ->and(reportPageMetricValue($text, 'Open'))->toBe(4)
        ->and(reportPageMetricValue($text, 'Overdue'))->toBe(1);

    expect($text)
        ->toContain('Department One')
        ->toContain('Agent Alpha')
        ->toContain('Agent Beta')
        ->not->toContain('Department Two')
        ->not->toContain('Agent Gamma');
});

it('denies inactive users access to report pages', function (string $role, string $panel) {
    $user = ($this->makeUser)($role, false);

    if ($role === 'Customer') {
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => Customer::factory()->create()->id,
        ]);
    }

    $this->actingAs($user);

    $this->get('/'.$panel.'/reports')->assertForbidden();
})->with([
    'inactive admin' => ['Admin', 'admin'],
    'inactive supervisor' => ['Supervisor', 'supervisor'],
]);

it('denies pending customer accounts access to reports', function () {
    $customer = Customer::factory()->create();
    $user = ($this->makeUser)('Customer', true);
    $approver = User::factory()->create(['active' => true]);

    CustomerAccount::factory()->pending()->create([
        'user_id' => $user->id,
        'customer_id' => $customer->id,
    ]);

    $this->actingAs($user);

    $this->get('/admin/reports')->assertForbidden();
    $this->get('/supervisor/reports')->assertForbidden();
});

it('redirects roles from report pages outside their authorization to their own panel', function (string $role, string $panel) {
    $user = ($this->makeUser)($role);

    $this->actingAs($user);

    $this->get('/'.$panel.'/reports')->assertRedirect('/'.strtolower($role));
})->with([
    'agent to admin reports' => ['Agent', 'admin'],
    'agent to supervisor reports' => ['Agent', 'supervisor'],
    'supervisor to admin reports' => ['Supervisor', 'admin'],
    'admin to supervisor reports' => ['Admin', 'supervisor'],
]);

it('denies a Customer without an account access to report pages', function (string $panel) {
    $this->actingAs(($this->makeUser)('Customer'));

    $this->get('/'.$panel.'/reports')->assertForbidden();
})->with(['admin', 'supervisor']);

/**
 * @param  array<string, int>  $counts
 */
function reportMetricCount(array $counts, string $key): int
{
    return (int) ($counts[$key] ?? 0);
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function reportMetricRow(array $rows, string $name): array
{
    foreach ($rows as $row) {
        if (is_array($row) && ($row['name'] ?? null) === $name) {
            return $row;
        }
    }

    return ['name' => $name];
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 */
function reportMetricRowCount(array $rows, string $name, string $key): int
{
    return (int) (reportMetricRow($rows, $name)[$key] ?? 0);
}

function reportPageVisibleText(string $html): string
{
    if (trim($html) === '') {
        return '';
    }

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    $xpath = new DOMXPath($document);

    foreach ($xpath->query('//script | //style') as $node) {
        $node->parentNode?->removeChild($node);
    }

    return preg_replace('/\s+/', ' ', trim($document->textContent)) ?? '';
}

function reportMetricIsAccessLookup(string $query): bool
{
    return str_contains($query, 'department_user') || str_contains($query, 'customer_accounts');
}

function reportPageMetricValue(string $text, string $label): ?int
{
    if (preg_match('/'.preg_quote($label, '/').'\s*(?:tickets?)?\s*[:#]?\s*([0-9]+)/i', $text, $matches) === 1) {
        return (int) $matches[1];
    }

    return null;
}
