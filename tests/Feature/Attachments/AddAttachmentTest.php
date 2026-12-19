<?php

use App\Actions\AddAttachment;
use App\Enums\CommentVisibility;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Support\Attachments\AttachmentValidator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function t043OoxmlFile(string $extension): UploadedFile
{
    $mainPart = $extension === 'docx'
        ? 'word/document.xml'
        : 'xl/workbook.xml';
    $contentType = $extension === 'docx'
        ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'
        : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    $path = tempnam(sys_get_temp_dir(), 't043');

    if ($path === false) {
        throw new RuntimeException('Unable to create a temporary OOXML file.');
    }

    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::OVERWRITE);
    $archive->addFromString(
        '[Content_Types].xml',
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Override PartName="/'.$mainPart.'" ContentType="'.$contentType.'"/>'
        .'</Types>'
    );
    $archive->addFromString($mainPart, '<document/>');
    $archive->close();

    $content = file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent(
        'sample.'.$extension,
        is_string($content) ? $content : ''
    );
}

function t043AllowedFile(string $extension): UploadedFile
{
    return match ($extension) {
        'jpg', 'jpeg', 'png', 'gif', 'webp' => UploadedFile::fake()->image('sample.'.$extension, 10, 10),
        'pdf' => UploadedFile::fake()->createWithContent(
            'sample.pdf',
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"
        ),
        'doc' => UploadedFile::fake()->createWithContent(
            'sample.doc',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 512)
        ),
        'xls' => UploadedFile::fake()->createWithContent(
            'sample.xls',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 512)
        ),
        'docx', 'xlsx' => t043OoxmlFile($extension),
        'txt' => UploadedFile::fake()->createWithContent('sample.txt', "Plain text content.\n"),
        'csv' => UploadedFile::fake()->createWithContent('sample.csv', "name,email\nJane,jane@example.test\n"),
    };
}

function t043ZipContent(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 't043');

    if ($path === false) {
        throw new RuntimeException('Unable to create a temporary ZIP file.');
    }

    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::OVERWRITE);

    foreach ($entries as $name => $content) {
        $archive->addFromString($name, $content);
    }

    $archive->close();

    $content = file_get_contents($path);
    unlink($path);

    return is_string($content) ? $content : '';
}

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Storage::fake('private');
    Storage::fake('public');

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeActor = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeAgent = function (Department $department): User {
        $agent = ($this->makeActor)('Agent');
        $agent->departments()->attach($department);

        return $agent;
    };

    $this->makeTicket = function (
        Customer $customer,
        Department $department,
        ?User $assignee = null
    ): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
        ]);
    };

    $this->attachCustomerAccount = function (User $user, Customer $customer): void {
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);
    };

    $this->makeComment = function (
        Ticket $ticket,
        User $author,
        CommentVisibility $visibility
    ): TicketComment {
        $factory = $visibility === CommentVisibility::InternalNote
            ? TicketComment::factory()->internalNote()
            : TicketComment::factory();

        return $factory->create([
            'ticket_id' => $ticket->id,
            'author_user_id' => $author->id,
        ]);
    };
});

it('accepts every allowed attachment format', function (string $extension) {
    $file = t043AllowedFile($extension);

    $metadata = app(AttachmentValidator::class)->validate($file);

    expect($metadata['extension'])->toBe($extension)
        ->and($metadata['original_name'])->toBe($file->getClientOriginalName())
        ->and($metadata['mime_type'])->not->toBeEmpty()
        ->and($metadata['size_bytes'])->toBe($file->getSize());
})->with([
    'jpg',
    'jpeg',
    'png',
    'gif',
    'webp',
    'pdf',
    'doc',
    'docx',
    'xls',
    'xlsx',
    'txt',
    'csv',
]);

it('stores attachment metadata and the file privately with uploader and timestamp', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, $agent);

    $this->actingAs($agent);

    $attachment = app(AddAttachment::class)->execute([
        'file' => UploadedFile::fake()->image('evidence.png', 10, 10),
        'ticket_id' => $ticket->id,
    ], $agent);

    expect($attachment)->toBeInstanceOf(Attachment::class)
        ->and($attachment->ticket_id)->toBe($ticket->id)
        ->and($attachment->ticket_comment_id)->toBeNull()
        ->and($attachment->uploader_user_id)->toBe($agent->id)
        ->and($attachment->original_name)->toBe('evidence.png')
        ->and($attachment->mime_type)->toBe('image/png')
        ->and($attachment->size_bytes)->toBeGreaterThan(0)
        ->and($attachment->uploaded_at)->not->toBeNull()
        ->and(Storage::disk('private')->exists($attachment->storage_key))->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('allows a Customer to upload directly to their own ticket without a comment', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)($customer, Department::factory()->create());

    $this->actingAs($customerUser);

    $attachment = app(AddAttachment::class)->execute([
        'file' => t043AllowedFile('pdf'),
        'ticket_id' => $ticket->id,
    ], $customerUser);

    expect($attachment->ticket_id)->toBe($ticket->id)
        ->and($attachment->ticket_comment_id)->toBeNull()
        ->and($attachment->uploader_user_id)->toBe($customerUser->id)
        ->and(Storage::disk('private')->exists($attachment->storage_key))->toBeTrue();
});

it('allows a Customer to attach a file to their own customer-visible reply', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($customer, $department, $agent);
    $comment = ($this->makeComment)($ticket, $agent, CommentVisibility::CustomerVisible);

    $this->actingAs($customerUser);

    $attachment = app(AddAttachment::class)->execute([
        'file' => t043AllowedFile('txt'),
        'ticket_id' => $ticket->id,
        'ticket_comment_id' => $comment->id,
    ], $customerUser);

    expect($attachment->ticket_id)->toBe($ticket->id)
        ->and($attachment->ticket_comment_id)->toBe($comment->id)
        ->and($attachment->uploader_user_id)->toBe($customerUser->id);
});

it('denies a Customer from attaching a file to an internal note', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($customer, $department, $agent);
    $internalNote = ($this->makeComment)($ticket, $agent, CommentVisibility::InternalNote);

    $this->actingAs($customerUser);

    expect(fn () => app(AddAttachment::class)->execute([
        'file' => t043AllowedFile('png'),
        'ticket_id' => $ticket->id,
        'ticket_comment_id' => $internalNote->id,
    ], $customerUser))->toThrow(AuthorizationException::class);

    expect(Attachment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBeEmpty();
});

it('denies a Customer from attaching a file to another customer ticket', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $otherTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create()
    );

    $this->actingAs($customerUser);

    expect(fn () => app(AddAttachment::class)->execute([
        'file' => t043AllowedFile('png'),
        'ticket_id' => $otherTicket->id,
    ], $customerUser))->toThrow(AuthorizationException::class);

    expect(Attachment::withoutGlobalScopes()->where('ticket_id', $otherTicket->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBeEmpty();
});

it('rejects a comment that belongs to another ticket', function () {
    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department);
    $otherTicket = ($this->makeTicket)(Customer::factory()->create(), $department);
    $otherComment = ($this->makeComment)($otherTicket, $admin, CommentVisibility::CustomerVisible);

    $this->actingAs($admin);

    expect(fn () => app(AddAttachment::class)->execute([
        'file' => t043AllowedFile('png'),
        'ticket_id' => $ticket->id,
        'ticket_comment_id' => $otherComment->id,
    ], $admin))->toThrow(AuthorizationException::class);

    expect(Attachment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBeEmpty();
});

it('rejects disallowed, unsafe, or signature-mismatched files without storing anything', function (
    string $name,
    string $content
) {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, $agent);

    $this->actingAs($agent);

    expect(fn () => app(AddAttachment::class)->execute([
        'file' => UploadedFile::fake()->createWithContent($name, $content),
        'ticket_id' => $ticket->id,
    ], $agent))->toThrow(ValidationException::class);

    expect(Attachment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBeEmpty();
})->with([
    'svg' => ['image.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>'],
    'archive' => ['archive.zip', t043ZipContent(['notes.txt' => 'archive'])],
    'executable' => ['program.exe', 'MZ'.str_repeat("\0", 128)],
    'pdf with png signature' => ['fake.pdf', "\x89PNG\r\n\x1A\n".str_repeat("\0", 128)],
    'png with pdf signature' => ['fake.png', "%PDF-1.4\n".str_repeat("\0", 128)],
    'archive disguised as docx' => ['fake.docx', t043ZipContent(['notes.txt' => 'archive'])],
]);

it('rejects attachments larger than 10 MB without storing anything', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, $agent);

    $file = UploadedFile::fake()->createWithContent(
        'large.txt',
        str_repeat('A', AttachmentValidator::MAX_SIZE_BYTES + 1)
    );

    $this->actingAs($agent);

    expect(fn () => app(AddAttachment::class)->execute([
        'file' => $file,
        'ticket_id' => $ticket->id,
    ], $agent))->toThrow(ValidationException::class);

    expect(Attachment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBeEmpty();
});

it('accepts an attachment at the 10 MB limit', function () {
    $header = "%PDF-1.4\n";

    $file = UploadedFile::fake()->createWithContent(
        'limit.pdf',
        $header.str_repeat('A', AttachmentValidator::MAX_SIZE_BYTES - strlen($header))
    );

    $metadata = app(AttachmentValidator::class)->validate($file);

    expect($metadata['size_bytes'])->toBe(AttachmentValidator::MAX_SIZE_BYTES);
});
