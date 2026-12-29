<?php

use App\Actions\ChangeTicketStatus;
use App\Enums\CommentVisibility;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket as AdminViewTicket;
use App\Filament\Agent\Resources\TicketResource\Pages\ViewTicket as AgentViewTicket;
use App\Filament\Supervisor\Resources\TicketResource\Pages\ViewTicket as SupervisorViewTicket;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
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

    $this->makeActor = function (string $roleName): User {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeTicket = function (?User $assignee = null): Ticket {
        return Ticket::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'department_id' => Department::factory()->create()->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
            'status' => TicketStatus::New,
        ]);
    };
});

it('exposes staff ticket action controls in every staff panel', function (string $panel, string $page) {
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel($panel));

    Livewire::test($page, ['record' => $ticket->id])
        ->assertSee('Reply')
        ->assertSee('Internal note')
        ->assertSee('Attach file')
        ->assertSee('Change status');
})->with([
    'admin' => ['admin', AdminViewTicket::class],
    'supervisor' => ['supervisor', SupervisorViewTicket::class],
    'agent' => ['agent', AgentViewTicket::class],
]);

it('adds customer-visible replies and internal notes from the staff ticket page', function () {
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = Livewire::test(AdminViewTicket::class, ['record' => $ticket->id])
        ->mountAction('reply');
    $component->set('mountedActions.0.data.body', 'We are looking into this.');
    $component->callMountedAction()
        ->assertHasNoActionErrors();

    $component = Livewire::test(AdminViewTicket::class, ['record' => $ticket->id])
        ->mountAction('internal_note');
    $component->set('mountedActions.0.data.body', 'Customer has a legacy plan.');
    $component->callMountedAction()
        ->assertHasNoActionErrors();

    $reply = TicketComment::query()
        ->where('ticket_id', $ticket->id)
        ->where('visibility', CommentVisibility::CustomerVisible->value)
        ->sole();

    $note = TicketComment::query()
        ->where('ticket_id', $ticket->id)
        ->where('visibility', CommentVisibility::InternalNote->value)
        ->sole();

    expect($reply->body)->toBe('We are looking into this.')
        ->and($reply->author_user_id)->toBe($admin->id)
        ->and($note->body)->toBe('Customer has a legacy plan.')
        ->and($note->author_user_id)->toBe($admin->id);
});

it('uploads ticket-level attachments from the staff ticket page', function () {
    $agent = ($this->makeActor)('Agent');
    $ticket = ($this->makeTicket)($agent);

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(AgentViewTicket::class, ['record' => $ticket->id])
        ->callAction('attachment', [
            'file' => UploadedFile::fake()->createWithContent('evidence.txt', "Evidence\n"),
        ]);

    $attachment = Attachment::query()->where('ticket_id', $ticket->id)->sole();

    expect($attachment->ticket_comment_id)->toBeNull()
        ->and($attachment->uploader_user_id)->toBe($agent->id)
        ->and($attachment->original_name)->toBe('evidence.txt')
        ->and(Storage::disk('private')->exists($attachment->storage_key))->toBeTrue();
});

it('changes status, records history, and refreshes the viewed ticket', function () {
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)(($this->makeActor)('Agent'));

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = Livewire::test(AdminViewTicket::class, ['record' => $ticket->id])
        ->mountAction('change_status');
    $component->set('mountedActions.0.data.status', TicketStatus::InProgress->value);
    $component->callMountedAction();

    $component->assertHasNoActionErrors();

    expect($ticket->refresh()->status)->toBe(TicketStatus::InProgress)
        ->and($ticket->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(1)
        ->and($component->instance()->getRecord()->status)->toBe(TicketStatus::InProgress);
});

it('offers each role only the status changes it can make', function (
    string $roleName,
    TicketStatus $status,
    bool $assigned,
    array $expected
) {
    $agent = ($this->makeActor)('Agent');
    $ticket = ($this->makeTicket)($assigned ? $agent : null);
    $ticket->forceFill(['status' => $status])->save();
    $agent->departments()->attach($ticket->department_id);
    $actor = $roleName === 'Agent' ? $agent : ($this->makeActor)($roleName);

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($ticket->department_id);
    }

    expect(app(ChangeTicketStatus::class)->allowedTargetStatuses($ticket, $actor))->toBe($expected);
})->with([
    'Agent on New' => ['Agent', TicketStatus::New, true, ['In Progress', 'Resolved']],
    'Agent on Resolved' => ['Agent', TicketStatus::Resolved, true, []],
    'Agent on Closed' => ['Agent', TicketStatus::Closed, true, []],
    'Supervisor on New' => ['Supervisor', TicketStatus::New, true, []],
    'Supervisor on Resolved' => ['Supervisor', TicketStatus::Resolved, true, ['Closed', 'In Progress', 'Pending Response']],
    'Supervisor on unassigned Closed' => ['Supervisor', TicketStatus::Closed, false, ['Pending Response']],
    'Admin on New' => ['Admin', TicketStatus::New, true, ['In Progress', 'Resolved']],
    'Admin on unassigned New' => ['Admin', TicketStatus::New, false, ['Resolved']],
]);

it('explains when no status change is available', function () {
    $agent = ($this->makeActor)('Agent');
    $ticket = ($this->makeTicket)($agent);
    $ticket->forceFill(['status' => TicketStatus::Resolved])->save();

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(AgentViewTicket::class, ['record' => $ticket->id])
        ->mountAction('change_status')
        ->assertMountedActionModalSee('No status change is available to you for this ticket.');
});
