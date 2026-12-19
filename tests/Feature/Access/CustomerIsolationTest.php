<?php

use App\Enums\CommentVisibility;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    Storage::fake('private');

    $this->makeUser = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeCustomerUser = function (Customer $customer): User {
        $user = ($this->makeUser)('Customer');
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user->fresh();
    };

    $this->makeTicket = function (Customer $customer): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => Department::factory()->create()->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
        ]);
    };

    $this->storeAttachment = function (Ticket $ticket, ?TicketComment $comment = null, string $name = 'evidence.txt', string $content = "Evidence\n"): Attachment {
        $key = "attachments/{$ticket->id}/".basename($name);
        Storage::disk('private')->put($key, $content);

        return Attachment::factory()->create([
            'ticket_id' => $ticket->id,
            'ticket_comment_id' => $comment?->id,
            'uploader_user_id' => User::factory()->create(['active' => true])->id,
            'storage_key' => $key,
            'original_name' => $name,
            'mime_type' => 'text/plain',
            'size_bytes' => strlen($content),
        ]);
    };
});

it('prevents customers from viewing internal notes', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer);
    $author = ($this->makeUser)('Agent');

    $internalNote = TicketComment::factory()->internalNote()->create([
        'ticket_id' => $ticket->id,
        'author_user_id' => $author->id,
    ]);

    $customerVisible = TicketComment::factory()->create([
        'ticket_id' => $ticket->id,
        'author_user_id' => $author->id,
        'visibility' => CommentVisibility::CustomerVisible,
    ]);

    $this->actingAs($customerUser);

    $context = new AccessContext($customerUser);
    $visibleIds = TicketComment::query()
        ->tap(fn ($query) => $context->visibility()->constrainTicketComments($query))
        ->pluck('id')
        ->all();

    expect($visibleIds)->toContain($customerVisible->id)
        ->not->toContain($internalNote->id)
        ->and($context->visibility()->canViewTicketComment($customerVisible->fresh(['ticket'])))->toBeTrue()
        ->and($context->visibility()->canViewTicketComment($internalNote->fresh(['ticket'])))->toBeFalse()
        ->and(Gate::forUser($customerUser)->allows('view', $internalNote->fresh(['ticket'])))->toBeFalse();
});

it('prevents customers from accessing internal-note attachments', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer);
    $author = ($this->makeUser)('Agent');

    $internalNote = TicketComment::factory()->internalNote()->create([
        'ticket_id' => $ticket->id,
        'author_user_id' => $author->id,
    ]);

    $internalAttachment = ($this->storeAttachment)($ticket, $internalNote, 'internal.txt', "Internal\n");
    $visibleAttachment = ($this->storeAttachment)($ticket, null, 'visible.txt', "Visible\n");

    $this->actingAs($customerUser);

    $context = new AccessContext($customerUser);
    $visibleIds = Attachment::query()
        ->tap(fn ($query) => $context->visibility()->constrainAttachments($query))
        ->pluck('id')
        ->all();

    expect($visibleIds)->toContain($visibleAttachment->id)
        ->not->toContain($internalAttachment->id)
        ->and($context->visibility()->canViewAttachment($internalAttachment->fresh(['ticket', 'ticketComment'])))->toBeFalse()
        ->and(Gate::forUser($customerUser)->allows('download', $internalAttachment->fresh(['ticket', 'ticketComment'])))->toBeFalse();

    $response = $this->get(route('attachments.download', $internalAttachment));

    $response->assertNotFound();
    expect($response->getContent())->toBe('');
});

it('prevents customers from directly downloading another customer\'s attachments', function () {
    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    $otherTicket = ($this->makeTicket)($otherCustomer);
    $attachment = ($this->storeAttachment)($otherTicket, null, 'other-customer.txt', "Secret\n");

    $this->actingAs($customerUser);

    $response = $this->get(route('attachments.download', $attachment));

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and(Gate::forUser($customerUser)->allows('download', $attachment->fresh(['ticket', 'ticketComment'])))->toBeFalse();
});

it('denies tampered attachment IDs with a neutral not-found response', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    $this->actingAs($customerUser);

    $response = $this->get(route('attachments.download', 999999));

    $response->assertNotFound();
    expect($response->getContent())->toBe('');
});
