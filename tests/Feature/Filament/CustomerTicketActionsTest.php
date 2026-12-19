<?php

use App\Enums\CommentVisibility;
use App\Enums\TicketStatus;
use App\Filament\Customer\Resources\TicketResource\Pages\ViewTicket as CustomerViewTicket;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    Storage::fake('private');

    $this->makeCustomerUser = function (Customer $customer): User {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole('Customer');

        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user;
    };

    $this->makeTicket = function (Customer $customer): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => Department::factory()->create()->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
            'status' => TicketStatus::New,
        ]);
    };
});

it('shows reply and attachment actions but not internal note or status actions to customers', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer);

    $this->actingAs($customerUser);
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    Livewire::test(CustomerViewTicket::class, ['record' => $ticket->id])
        ->assertSee('Reply')
        ->assertSee('Attach file')
        ->assertDontSee('Internal note')
        ->assertDontSee('Change status');
});

it('adds a customer-visible reply from the customer ticket page', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer);

    $this->actingAs($customerUser);
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    $component = Livewire::test(CustomerViewTicket::class, ['record' => $ticket->id])
        ->mountAction('reply');
    $component->set('mountedActions.0.data.body', 'Any update on this?');
    $component->callMountedAction()
        ->assertHasNoActionErrors();

    $comment = TicketComment::query()->where('ticket_id', $ticket->id)->sole();

    expect($comment->visibility)->toBe(CommentVisibility::CustomerVisible)
        ->and($comment->author_user_id)->toBe($customerUser->id)
        ->and($comment->body)->toBe('Any update on this?');
});

it('uploads a direct ticket-level attachment from the customer ticket page', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer);

    $this->actingAs($customerUser);
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    Livewire::test(CustomerViewTicket::class, ['record' => $ticket->id])
        ->callAction('attachment', data: [
            'file' => UploadedFile::fake()->createWithContent('details.txt', "Details\n"),
        ])
        ->assertHasNoActionErrors();

    $attachment = Attachment::query()->where('ticket_id', $ticket->id)->sole();

    expect($attachment->ticket_comment_id)->toBeNull()
        ->and($attachment->uploader_user_id)->toBe($customerUser->id)
        ->and($attachment->original_name)->toBe('details.txt')
        ->and(Storage::disk('private')->exists($attachment->storage_key))->toBeTrue();
});
