<?php

use App\Exports\VisibleTicketsExport;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

const PRIVATE_EXPORT_DEPT_ONE_TICKET = 'PRIVATE-EXPORT-DEPT-ONE';
const PRIVATE_EXPORT_DEPT_TWO_TICKET = 'PRIVATE-EXPORT-DEPT-TWO';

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

    $this->makeCustomerUser = function (Customer $customer): User {
        $user = ($this->makeUser)('Customer');
        $approver = ($this->makeUser)('Admin');

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user->fresh();
    };

    $this->makePrivateExportFixture = function (): array {
        $departmentOne = Department::factory()->named('North Support')->create();
        $departmentTwo = Department::factory()->named('South Support')->create();

        $admin = ($this->makeUser)('Admin');

        $supervisorOne = ($this->makeUser)('Supervisor');
        $supervisorOne->departments()->attach($departmentOne);
        $supervisorOne = $supervisorOne->fresh();

        $supervisorTwo = ($this->makeUser)('Supervisor');
        $supervisorTwo->departments()->attach($departmentTwo);
        $supervisorTwo = $supervisorTwo->fresh();

        $agent = ($this->makeUser)('Agent');
        $agent->departments()->attach($departmentOne);
        $agent = $agent->fresh();

        $customerOne = Customer::factory()->create();
        $customerTwo = Customer::factory()->create();

        $customerOneUser = ($this->makeCustomerUser)($customerOne);
        $customerTwoUser = ($this->makeCustomerUser)($customerTwo);

        $makeTicket = function (string $title, Customer $customer, Department $department, ?User $assignee = null) use ($admin): Ticket {
            $factory = Ticket::factory()
                ->forCustomer($customer)
                ->forDepartment($department)
                ->createdBy($admin);

            if ($assignee !== null) {
                $factory = $factory->assignedTo($assignee);
            }

            return $factory->create([
                'title' => $title,
                'description' => 'Description for '.$title,
            ]);
        };

        $departmentOneTicket = $makeTicket(PRIVATE_EXPORT_DEPT_ONE_TICKET, $customerOne, $departmentOne, $agent);
        $departmentTwoTicket = $makeTicket(PRIVATE_EXPORT_DEPT_TWO_TICKET, $customerTwo, $departmentTwo);

        return [
            'admin' => $admin,
            'supervisorOne' => $supervisorOne,
            'supervisorTwo' => $supervisorTwo,
            'agent' => $agent,
            'customerOneUser' => $customerOneUser,
            'customerTwoUser' => $customerTwoUser,
            'departmentOne' => $departmentOne,
            'departmentTwo' => $departmentTwo,
            'departmentOneTicket' => $departmentOneTicket,
            'departmentTwoTicket' => $departmentTwoTicket,
        ];
    };
});

it('stores generated exports privately and streams them to the authorized generator', function () {
    $fixture = ($this->makePrivateExportFixture)();
    $this->actingAs($fixture['admin']);

    $download = privateExportGenerate(VisibleTicketsExport::class);
    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(privateExportResponseText($response))->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET)
        ->and(privateExportResponseText($response))->toContain(PRIVATE_EXPORT_DEPT_TWO_TICKET);
});

it('denies cross-role downloads of an admin generated export', function (string $actorKey) {
    $fixture = ($this->makePrivateExportFixture)();

    $this->actingAs($fixture['admin']);
    $download = privateExportGenerate(VisibleTicketsExport::class);

    $this->actingAs($fixture[$actorKey]);
    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET)
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_TWO_TICKET);
})->with([
    'supervisor' => ['supervisorOne'],
    'agent' => ['agent'],
    'customer' => ['customerOneUser'],
]);

it('denies a same-role user downloading another scoped export', function () {
    $fixture = ($this->makePrivateExportFixture)();

    $this->actingAs($fixture['supervisorOne']);
    $download = privateExportGenerate(VisibleTicketsExport::class);

    $this->actingAs($fixture['supervisorTwo']);
    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET);
});

it('reauthorizes export scope at download time', function () {
    $fixture = ($this->makePrivateExportFixture)();

    $this->actingAs($fixture['supervisorOne']);
    $download = privateExportGenerate(VisibleTicketsExport::class);

    $fixture['supervisorOne']->departments()->detach($fixture['departmentOne']);
    $this->actingAs($fixture['supervisorOne']->fresh());

    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET);
});

it('reauthorizes active user state at download time', function () {
    $fixture = ($this->makePrivateExportFixture)();

    $this->actingAs($fixture['agent']);
    $download = privateExportGenerate(VisibleTicketsExport::class);

    $fixture['agent']->forceFill(['active' => false])->save();
    $this->actingAs($fixture['agent']->fresh());

    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET);
});

it('denies guests and tampered identifiers with a neutral not found response', function () {
    privateExportRequireDownloadRoute();

    $guestResponse = $this->get(route('exports.download', 'not-a-real-export'));
    $guestResponse->assertNotFound();
    expect($guestResponse->getContent())->toBe('');

    $fixture = ($this->makePrivateExportFixture)();
    $this->actingAs($fixture['admin']);

    $tamperedResponse = $this->get(route('exports.download', 'not-a-real-export'));
    $tamperedResponse->assertNotFound();
    expect($tamperedResponse->getContent())->toBe('');
});

it('denies expired export downloads with a neutral not found response', function () {
    $fixture = ($this->makePrivateExportFixture)();
    $this->actingAs($fixture['admin']);
    $download = privateExportGenerate(VisibleTicketsExport::class);

    $this->travel(2)->hours();

    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET)
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_TWO_TICKET);
});

it('reauthorizes role and permission changes at download time', function () {
    $fixture = ($this->makePrivateExportFixture)();
    $this->actingAs($fixture['admin']);
    $download = privateExportGenerate(VisibleTicketsExport::class);

    $fixture['admin']->syncRoles([]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($fixture['admin']->fresh());

    $response = $this->get(privateExportDownloadUrl($download['identifier']));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(privateExportResponseText($response))->not->toContain(PRIVATE_EXPORT_DEPT_ONE_TICKET);
});

function privateExportRequireDownloadRoute(): void
{
    expect(Route::has('exports.download'))->toBeTrue('Missing export download route [exports.download].');
}

function privateExportRequireExportClass(string $exportClass): void
{
    expect(class_exists($exportClass))->toBeTrue("Missing export class [{$exportClass}].");
}

/**
 * @param  array<string, mixed>  $filters
 * @return array{path: string, identifier: string}
 */
function privateExportGenerate(string $exportClass, string $format = 'csv', array $filters = []): array
{
    privateExportRequireExportClass($exportClass);
    privateExportRequireDownloadRoute();

    $export = app($exportClass);

    expect(method_exists($export, 'generate'))->toBeTrue("Missing generate() method on [{$exportClass}].");

    $result = $export->generate($format, $filters);
    $path = null;
    $identifier = null;

    if (is_string($result)) {
        $path = $result;
        $identifier = $result;
    } elseif (is_array($result)) {
        $path = $result['path'] ?? $result['storage_key'] ?? null;
        $identifier = $result['token'] ?? $result['id'] ?? $path;
    }

    if (is_int($identifier)) {
        $identifier = (string) $identifier;
    }

    expect($path)->toBeString('Export generation must provide a private disk path.')
        ->and($identifier)->toBeString('Export generation must provide a download identifier.')
        ->and(Storage::disk('private')->exists($path))->toBeTrue('Generated export is not stored on the private disk.')
        ->and(Storage::disk('public')->exists($path))->toBeFalse('Generated export is visible on the public disk.');

    return [
        'path' => $path,
        'identifier' => $identifier,
    ];
}

function privateExportDownloadUrl(string $identifier): string
{
    privateExportRequireDownloadRoute();

    return route('exports.download', $identifier);
}

function privateExportResponseText(TestResponse $response): string
{
    return method_exists($response, 'streamedContent') ? $response->streamedContent() : (string) $response->getContent();
}
