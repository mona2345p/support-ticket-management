<?php

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Exports\VisibleTicketsExport;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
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

    $this->makeAdmin = function (): User {
        $admin = User::factory()->create(['active' => true]);
        $admin->assignRole('Admin');

        return $admin;
    };

    $this->makeTicket = function (string $title, TicketStatus $status, TicketPriority $priority): void {
        $creator = User::factory()->create(['active' => true]);

        Ticket::factory()
            ->forCustomer(Customer::factory()->create())
            ->forDepartment(Department::factory()->create())
            ->createdBy($creator)
            ->create([
                'title' => $title,
                'description' => 'Description for '.$title,
                'status' => $status,
                'priority' => $priority,
            ]);
    };
});

it('produces header only exports when no records are authorized', function (string $format) {
    $admin = ($this->makeAdmin)();
    $this->actingAs($admin);

    $path = exportOutputGenerate($format);
    $text = exportOutputText($path, $format);

    expect($text)
        ->toContain('ID')
        ->toContain('Title')
        ->toContain('Status')
        ->toContain('Priority')
        ->toContain('Department');

    if ($format === 'csv') {
        expect(exportOutputCsvRows($text))->toHaveCount(1);
    } else {
        expect(exportOutputXlsxRowCount($path))->toBe(1);
    }
})->with([
    'csv' => ['csv'],
    'xlsx' => ['xlsx'],
]);

it('applies filters while exporting authorized tickets', function (array $filters, array $expectedTitles, array $forbiddenTitles) {
    $admin = ($this->makeAdmin)();
    $this->actingAs($admin);

    ($this->makeTicket)('FILTER-STATUS-IN-PROGRESS', TicketStatus::InProgress, TicketPriority::Medium);
    ($this->makeTicket)('FILTER-STATUS-NEW', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('FILTER-PRIORITY-HIGH', TicketStatus::New, TicketPriority::High);
    ($this->makeTicket)('FILTER-PRIORITY-LOW', TicketStatus::New, TicketPriority::Low);

    $path = exportOutputGenerate('csv', $filters);
    $text = exportOutputText($path, 'csv');

    foreach ($expectedTitles as $title) {
        expect($text)->toContain($title);
    }

    foreach ($forbiddenTitles as $title) {
        expect($text)->not->toContain($title);
    }
})->with([
    'status' => [
        ['status' => TicketStatus::InProgress->value],
        ['FILTER-STATUS-IN-PROGRESS'],
        ['FILTER-STATUS-NEW', 'FILTER-PRIORITY-HIGH', 'FILTER-PRIORITY-LOW'],
    ],
    'priority' => [
        ['priority' => TicketPriority::High->value],
        ['FILTER-PRIORITY-HIGH'],
        ['FILTER-STATUS-IN-PROGRESS', 'FILTER-STATUS-NEW', 'FILTER-PRIORITY-LOW'],
    ],
]);

it('configures the private export disk as non-public storage', function () {
    expect(config('filesystems.disks.private.driver'))->toBe('local')
        ->and(realpath((string) config('filesystems.disks.private.root')))->toBe(realpath(storage_path('app/private')))
        ->and(config('filesystems.disks.private.visibility'))->toBe('private')
        ->and(config('filesystems.disks.private.serve'))->toBeFalse()
        ->and(config('filesystems.disks.public.visibility'))->toBe('public');
});

it('generates ticket exports in bounded database chunks', function () {
    $admin = ($this->makeAdmin)();
    $this->actingAs($admin);

    ($this->makeTicket)('CHUNK-A', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('CHUNK-B', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('CHUNK-C', TicketStatus::New, TicketPriority::Medium);

    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $path = exportOutputGenerate('csv');
    $text = exportOutputText($path, 'csv');

    expect($text)->toContain('CHUNK-A')
        ->toContain('CHUNK-B')
        ->toContain('CHUNK-C')
        ->and(collect($statements)->contains(
            fn (string $sql): bool => str_contains($sql, 'from "tickets"')
                && str_contains($sql, 'order by "id" asc')
                && str_contains($sql, 'limit 500')
        ))->toBeTrue(implode("\n", $statements));
});

it('continues exporting tickets after the first five hundred rows', function () {
    $admin = ($this->makeAdmin)();
    $this->actingAs($admin);

    $customer = Customer::factory()->create();
    $department = Department::factory()->create();
    $creator = User::factory()->create(['active' => true]);

    Ticket::factory()
        ->count(501)
        ->forCustomer($customer)
        ->forDepartment($department)
        ->createdBy($creator)
        ->create([
            'title' => 'CHUNK-CONTINUATION',
            'description' => 'Chunk continuation fixture.',
        ]);

    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $path = exportOutputGenerate('csv');
    $text = exportOutputText($path, 'csv');
    $chunkQueries = collect($statements)
        ->filter(fn (string $sql): bool => str_contains($sql, 'from "tickets"')
            && str_contains($sql, 'order by "id" asc')
            && str_contains($sql, 'limit 500'))
        ->values();

    expect(exportOutputCsvRows($text))->toHaveCount(502)
        ->and($text)->toContain('CHUNK-CONTINUATION')
        ->and($chunkQueries)->toHaveCount(2)
        ->and($chunkQueries[1])->toContain('where "id" > ?');
});

it('neutralizes spreadsheet formula prefixes in csv cells', function () {
    $admin = ($this->makeAdmin)();
    $this->actingAs($admin);

    ($this->makeTicket)('=FORMULA-EQUALS', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('+FORMULA-PLUS', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('-FORMULA-MINUS', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('@FORMULA-AT', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)("\tFORMULA-TAB", TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)("\rFORMULA-CR", TicketStatus::New, TicketPriority::Medium);

    $path = exportOutputGenerate('csv');
    $text = exportOutputText($path, 'csv');

    expect($text)
        ->toContain('FORMULA-EQUALS')
        ->toContain('FORMULA-PLUS')
        ->toContain('FORMULA-MINUS')
        ->toContain('FORMULA-AT')
        ->toContain('FORMULA-TAB')
        ->toContain('FORMULA-CR');

    expect(exportOutputUnsafeCsvCells($text))->toBeEmpty();
});

it('neutralizes spreadsheet formula prefixes in xlsx cells', function () {
    $admin = ($this->makeAdmin)();
    $this->actingAs($admin);

    ($this->makeTicket)('=FORMULA-EQUALS', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('+FORMULA-PLUS', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('-FORMULA-MINUS', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)('@FORMULA-AT', TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)("\tFORMULA-TAB", TicketStatus::New, TicketPriority::Medium);
    ($this->makeTicket)("\rFORMULA-CR", TicketStatus::New, TicketPriority::Medium);

    $path = exportOutputGenerate('xlsx');
    $text = exportOutputText($path, 'xlsx');

    expect($text)
        ->toContain('FORMULA-EQUALS')
        ->toContain('FORMULA-PLUS')
        ->toContain('FORMULA-MINUS')
        ->toContain('FORMULA-AT')
        ->toContain('FORMULA-TAB')
        ->toContain('FORMULA-CR');

    expect(exportOutputUnsafeXlsxCells($path))->toBeEmpty();
});

function exportOutputRequireExportClass(string $exportClass): void
{
    expect(class_exists($exportClass))->toBeTrue("Missing export class [{$exportClass}].");
}

/**
 * @param  array<string, mixed>  $filters
 */
function exportOutputGenerate(string $format, array $filters = []): string
{
    $exportClass = VisibleTicketsExport::class;

    exportOutputRequireExportClass($exportClass);

    $export = app($exportClass);

    expect(method_exists($export, 'generate'))->toBeTrue("Missing generate() method on [{$exportClass}].");

    $path = $export->generate($format, $filters);

    expect($path)->toBeString("Export [{$exportClass}] must return a private disk path.")
        ->and(Storage::disk('private')->exists($path))->toBeTrue('Generated export is not stored on the private disk.')
        ->and(Storage::disk('public')->exists($path))->toBeFalse('Generated export is visible on the public disk.');

    return Storage::disk('private')->path($path);
}

function exportOutputText(string $path, string $format): string
{
    if ($format === 'xlsx') {
        return exportOutputXlsxText($path);
    }

    $contents = file_get_contents($path);

    expect($contents)->toBeString('Unable to read generated CSV export.');

    return $contents;
}

function exportOutputXlsxText(string $path): string
{
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue('XLSX export is not a valid workbook archive.');

    $text = '';

    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = $archive->getNameIndex($index);
        $contents = $archive->getFromIndex($index);

        if ($name !== false && $contents !== false && str_ends_with($name, '.xml')) {
            $text .= $contents."\n";
        }
    }

    $archive->close();

    return html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function exportOutputXlsxRowCount(string $path): int
{
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue('XLSX export is not a valid workbook archive.');

    $rows = 0;

    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = $archive->getNameIndex($index);
        $contents = $archive->getFromIndex($index);

        if ($name !== false && $contents !== false && str_starts_with($name, 'xl/worksheets/') && str_ends_with($name, '.xml')) {
            preg_match_all('/<row\b/i', $contents, $matches);
            $rows += count($matches[0]);
        }
    }

    $archive->close();

    return $rows;
}

/**
 * @return array<int, array<int, string>>
 */
function exportOutputCsvRows(string $text): array
{
    $handle = fopen('php://temp', 'r+');

    expect($handle)->toBeResource('Unable to parse generated CSV export.');

    fwrite($handle, $text);
    rewind($handle);

    $rows = [];

    while (($row = fgetcsv($handle)) !== false) {
        $cells = array_values(array_map(
            fn (?string $cell): string => $cell ?? '',
            $row
        ));

        if (array_filter($cells, fn (string $cell): bool => trim($cell) !== '') !== []) {
            $rows[] = $cells;
        }
    }

    fclose($handle);

    return $rows;
}

/**
 * @return array<int, string>
 */
function exportOutputUnsafeCsvCells(string $text): array
{
    $unsafe = [];

    foreach (exportOutputCsvRows($text) as $row) {
        foreach ($row as $cell) {
            if (preg_match('/\A[=+\-@\t\r]/', $cell) === 1) {
                $unsafe[] = $cell;
            }
        }
    }

    return $unsafe;
}

/**
 * @return array<int, string>
 */
function exportOutputUnsafeXlsxCells(string $path): array
{
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue('XLSX export is not a valid workbook archive.');

    $unsafe = [];

    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = $archive->getNameIndex($index);
        $contents = $archive->getFromIndex($index);

        if ($name === false || $contents === false || ! str_starts_with($name, 'xl/worksheets/') || ! str_ends_with($name, '.xml')) {
            continue;
        }

        preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $contents, $matches);

        foreach ($matches[1] as $cell) {
            $decoded = html_entity_decode($cell, ENT_QUOTES | ENT_XML1, 'UTF-8');

            if (preg_match('/\A[=+\-@\t\r]/', $decoded) === 1) {
                $unsafe[] = $decoded;
            }
        }
    }

    $archive->close();

    return $unsafe;
}
