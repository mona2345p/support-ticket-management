<?php

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Exports\CustomerDirectoryExport;
use App\Exports\VisibleReportExport;
use App\Exports\VisibleTicketsExport;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    Storage::fake('private');
    Storage::fake('public');

    $this->makeUser = function (string $role, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($role);

        return $user;
    };

    $this->makeCustomerUser = function (Customer $customer, bool $activeAccount = true): User {
        $user = ($this->makeUser)('Customer');
        $approver = ($this->makeUser)('Admin');
        $factory = CustomerAccount::factory()->for($user, 'user')->for($customer);

        $activeAccount
            ? $factory->active($approver)->create()
            : $factory->pending()->create(['approved_by_user_id' => null, 'approved_at' => null]);

        return $user->fresh();
    };

    $this->seedMatrix = function (): array {
        $deptA = Department::factory()->named('Dept A')->create();
        $deptB = Department::factory()->named('Dept B')->create();

        $admin = ($this->makeUser)('Admin');

        $supervisor = ($this->makeUser)('Supervisor');
        $supervisor->departments()->attach($deptA->id);
        $supervisor = $supervisor->fresh();

        $agent = ($this->makeUser)('Agent');
        $agent->departments()->attach($deptA->id);
        $agent = $agent->fresh();

        $otherAgent = ($this->makeUser)('Agent');
        $otherAgent->departments()->attach($deptA->id);

        $customerA = Customer::factory()->create([
            'name' => 'Customer A',
            'contact_identity' => 'customer-a@example.com',
            'contact_details' => ['email' => 'customer-a@example.com', 'phone' => '555-0001'],
        ]);
        $customerB = Customer::factory()->create([
            'name' => 'Customer B',
            'contact_identity' => 'customer-b@example.com',
            'contact_details' => ['email' => 'customer-b@example.com', 'phone' => '555-0002'],
        ]);
        $customerAUser = ($this->makeCustomerUser)($customerA);
        $customerBUser = ($this->makeCustomerUser)($customerB);

        $ticketA = Ticket::factory()
            ->forCustomer($customerA)
            ->forDepartment($deptA)
            ->createdBy($admin)
            ->assignedTo($agent)
            ->create([
                'title' => 'TICKET-A-DEPTA-ASSIGNED',
                'description' => 'Visible description A',
                'status' => TicketStatus::InProgress,
                'priority' => TicketPriority::High,
            ]);

        TicketComment::factory()->for($ticketA)->for($agent, 'author')->internalNote()->create([
            'body' => 'INTERNAL-NOTE-MUST-NOT-EXPORT',
        ]);
        TicketComment::factory()->for($ticketA)->for($customerAUser, 'author')->create([
            'body' => 'CUSTOMER-VISIBLE-REPLY',
        ]);

        $ticketB = Ticket::factory()
            ->forCustomer($customerB)
            ->forDepartment($deptB)
            ->createdBy($admin)
            ->create([
                'title' => 'TICKET-B-DEPTB-UNASSIGNED',
                'description' => 'Visible description B',
                'status' => TicketStatus::New,
                'priority' => TicketPriority::Low,
            ]);

        $ticketC = Ticket::factory()
            ->forCustomer($customerA)
            ->forDepartment($deptA)
            ->createdBy($admin)
            ->assignedTo($otherAgent)
            ->create([
                'title' => 'TICKET-C-DEPTA-OTHER-AGENT',
                'description' => 'Visible description C',
                'status' => TicketStatus::PendingResponse,
                'priority' => TicketPriority::Medium,
            ]);

        return compact('admin', 'supervisor', 'agent', 'customerAUser', 'customerBUser', 'customerA', 'customerB', 'ticketA', 'ticketB', 'ticketC', 'deptA', 'deptB');
    };
});

function matrixGenerate(string $exportClass, string $format = 'csv', array $filters = []): string
{
    expect(class_exists($exportClass))->toBeTrue("Missing export class [{$exportClass}].");

    $export = app($exportClass);
    expect(method_exists($export, 'generate'))->toBeTrue("Missing generate() method on [{$exportClass}].");

    $path = $export->generate($format, $filters);

    expect($path)->toBeString()->and(Storage::disk('private')->exists($path))->toBeTrue();

    return $path;
}

function matrixText(string $path, string $format): string
{
    $fullPath = Storage::disk('private')->path($path);

    if ($format === 'xlsx') {
        $archive = new ZipArchive;
        expect($archive->open($fullPath))->toBeTrue();
        $text = '';
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = $archive->getNameIndex($i);
            $contents = $archive->getFromIndex($i);
            if ($name !== false && $contents !== false && str_ends_with($name, '.xml')) {
                $text .= $contents."\n";
            }
        }
        $archive->close();

        return html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    $contents = file_get_contents($fullPath);
    expect($contents)->toBeString();

    return $contents;
}

function matrixRows(string $csv): array
{
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $csv);
    rewind($handle);
    $rows = [];
    while (($row = fgetcsv($handle)) !== false) {
        $rows[] = array_map(fn ($v) => $v ?? '', $row);
    }
    fclose($handle);

    return array_values(array_filter($rows, fn ($row) => array_filter($row, fn ($cell) => trim($cell) !== '') !== []));
}

it('allows admins to export all tickets in csv and xlsx', function (string $format) {
    $f = ($this->seedMatrix)();
    $this->actingAs($f['admin']);

    $path = matrixGenerate(VisibleTicketsExport::class, $format);
    $text = matrixText($path, $format);

    expect($text)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->toContain('TICKET-B-DEPTB-UNASSIGNED')
        ->toContain('TICKET-C-DEPTA-OTHER-AGENT')
        ->toContain('Customer A')
        ->toContain('Customer B');
})->with(['csv', 'xlsx']);

it('limits supervisor ticket exports to assigned departments only', function (string $format) {
    $f = ($this->seedMatrix)();
    $this->actingAs($f['supervisor']);

    $path = matrixGenerate(VisibleTicketsExport::class, $format);
    $text = matrixText($path, $format);

    expect($text)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->toContain('TICKET-C-DEPTA-OTHER-AGENT')
        ->not->toContain('TICKET-B-DEPTB-UNASSIGNED')
        ->not->toContain('Customer B');
})->with(['csv', 'xlsx']);

it('limits agent ticket exports to tickets assigned to that agent only', function (string $format) {
    $f = ($this->seedMatrix)();
    $this->actingAs($f['agent']);

    $path = matrixGenerate(VisibleTicketsExport::class, $format);
    $text = matrixText($path, $format);

    expect($text)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->not->toContain('TICKET-B-DEPTB-UNASSIGNED')
        ->not->toContain('TICKET-C-DEPTA-OTHER-AGENT');
})->with(['csv', 'xlsx']);

it('limits customer ticket exports to own tickets and customer-visible fields only', function (string $format) {
    $f = ($this->seedMatrix)();
    $this->actingAs($f['customerAUser']);

    $path = matrixGenerate(VisibleTicketsExport::class, $format);
    $text = matrixText($path, $format);

    expect($text)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->toContain('TICKET-C-DEPTA-OTHER-AGENT')
        ->not->toContain('TICKET-B-DEPTB-UNASSIGNED')
        ->not->toContain('INTERNAL-NOTE-MUST-NOT-EXPORT')
        ->not->toContain('Customer A')
        ->not->toContain('Customer B');

    if ($format === 'csv') {
        $rows = matrixRows($text);
        $header = $rows[0] ?? [];
        expect($header)
            ->toContain('ID')
            ->toContain('Title')
            ->toContain('Status')
            ->toContain('Priority')
            ->not->toContain('Customer')
            ->not->toContain('Assignee ID')
            ->not->toContain('Internal Note')
            ->not->toContain('Internal Notes');
    }
})->with(['csv', 'xlsx']);

it('restricts customer directory exports to admins only', function (string $role) {
    $f = ($this->seedMatrix)();
    $actor = match ($role) {
        'Supervisor' => $f['supervisor'],
        'Agent' => $f['agent'],
        'Customer' => $f['customerAUser'],
    };

    $this->actingAs($actor);

    expect(fn () => app(CustomerDirectoryExport::class)->generate('csv'))
        ->toThrow(AuthorizationException::class);
})->with(['Supervisor', 'Agent', 'Customer']);

it('allows admins to export the customer directory in csv and xlsx', function (string $format) {
    $f = ($this->seedMatrix)();
    $this->actingAs($f['admin']);

    $path = matrixGenerate(CustomerDirectoryExport::class, $format);
    $text = matrixText($path, $format);

    expect($text)
        ->toContain('Customer A')
        ->toContain('customer-a@example.com')
        ->toContain('Customer B')
        ->toContain('customer-b@example.com');
})->with(['csv', 'xlsx']);

it('allows admin, supervisor, and agent report exports only within scope and denies customers', function () {
    $f = ($this->seedMatrix)();

    $this->actingAs($f['admin']);
    $adminText = matrixText(matrixGenerate(VisibleReportExport::class, 'csv'), 'csv');
    expect($adminText)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->toContain('TICKET-B-DEPTB-UNASSIGNED')
        ->toContain('TICKET-C-DEPTA-OTHER-AGENT');

    $this->actingAs($f['supervisor']);
    $supervisorText = matrixText(matrixGenerate(VisibleReportExport::class, 'csv'), 'csv');
    expect($supervisorText)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->toContain('TICKET-C-DEPTA-OTHER-AGENT')
        ->not->toContain('TICKET-B-DEPTB-UNASSIGNED');

    $this->actingAs($f['agent']);
    $agentText = matrixText(matrixGenerate(VisibleReportExport::class, 'csv'), 'csv');
    expect($agentText)
        ->toContain('TICKET-A-DEPTA-ASSIGNED')
        ->not->toContain('TICKET-B-DEPTB-UNASSIGNED')
        ->not->toContain('TICKET-C-DEPTA-OTHER-AGENT');

    $this->actingAs($f['customerAUser']);
    expect(fn () => app(VisibleReportExport::class)->generate('csv'))
        ->toThrow(AuthorizationException::class);
});

it('supports xlsx report exports for authorized staff roles', function (string $role) {
    $f = ($this->seedMatrix)();
    $actor = match ($role) {
        'Admin' => $f['admin'],
        'Supervisor' => $f['supervisor'],
        'Agent' => $f['agent'],
    };
    $this->actingAs($actor);

    $path = matrixGenerate(VisibleReportExport::class, 'xlsx');
    $text = matrixText($path, 'xlsx');

    expect($text)->toContain('TICKET-A-DEPTA-ASSIGNED');

    if ($role === 'Admin') {
        expect($text)->toContain('TICKET-B-DEPTB-UNASSIGNED');
    }
    if ($role === 'Supervisor') {
        expect($text)->not->toContain('TICKET-B-DEPTB-UNASSIGNED');
    }
    if ($role === 'Agent') {
        expect($text)->not->toContain('TICKET-C-DEPTA-OTHER-AGENT');
    }
})->with(['Admin', 'Supervisor', 'Agent']);
