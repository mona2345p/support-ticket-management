<?php

use App\Actions\AddTicketReply;
use App\Actions\ChangeTicketStatus;
use App\Enums\CommentVisibility;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketComment;
use App\Models\User;
use App\Notifications\CustomerTicketStatusChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->failingTransport = new class implements TransportInterface
    {
        public int $attempts = 0;

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            $this->attempts++;

            throw new TransportException('Simulated mail transport failure.');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    };

    Mail::extend('failing', fn () => $this->failingTransport);

    config([
        'mail.default' => 'failing',
        'mail.mailers.failing' => ['transport' => 'failing'],
        'queue.default' => 'sync',
    ]);

    $this->makeActor = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeAgent = function (Department $department, bool $active = true): User {
        $agent = ($this->makeActor)('Agent', $active);
        $agent->departments()->attach($department);

        return $agent->fresh();
    };

    $this->makeSupervisor = function (Department ...$departments): User {
        $supervisor = ($this->makeActor)('Supervisor');

        foreach ($departments as $department) {
            $supervisor->departments()->attach($department);
        }

        return $supervisor->fresh();
    };

    $this->makeCustomerUser = function (Customer $customer, bool $active = true): User {
        $user = ($this->makeActor)('Customer');
        $approver = User::factory()->create(['active' => true]);

        $account = $active
            ? CustomerAccount::factory()->active($approver)
            : CustomerAccount::factory()->pending();

        $account->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user;
    };

    $this->makeTicket = function (
        Customer $customer,
        Department $department,
        ?User $assignee = null,
        ?User $creator = null,
        TicketStatus $status = TicketStatus::New,
    ): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => ($creator ?? User::factory()->create(['active' => true]))->id,
            'status' => $status,
            'version' => 0,
        ]);
    };
});

it('keeps a committed status change when customer mail delivery fails', function () {
    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)(
        $customer,
        $department,
        $assignedAgent,
        $creatorAgent,
        TicketStatus::New,
    );
    $originalVersion = $ticket->version;

    $updated = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $originalVersion,
    ], $admin);

    expect($this->failingTransport->attempts)->toBeGreaterThanOrEqual(1)
        ->and($updated->status)->toBe(TicketStatus::InProgress)
        ->and($updated->version)->toBe($originalVersion + 1);

    $freshTicket = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);
    $activity = TicketActivity::query()->where('ticket_id', $ticket->id)->sole();

    expect($freshTicket->status)->toBe(TicketStatus::InProgress)
        ->and($freshTicket->version)->toBe($originalVersion + 1)
        ->and($activity->event)->toBe('status_changed')
        ->and($activity->actor_user_id)->toBe($admin->id)
        ->and($activity->before)->toBe(['status' => TicketStatus::New->value])
        ->and($activity->after)->toBe(['status' => TicketStatus::InProgress->value]);
});

it('keeps a committed customer-visible reply when customer mail delivery fails', function () {
    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)(
        $customer,
        $department,
        $assignedAgent,
        $creatorAgent,
        TicketStatus::InProgress,
    );
    $originalVersion = $ticket->version;
    $body = 'The replacement part has been installed and tested.';

    $comment = app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => $body,
    ], $admin);

    expect($this->failingTransport->attempts)->toBeGreaterThanOrEqual(1)
        ->and($comment->ticket_id)->toBe($ticket->id)
        ->and($comment->author_user_id)->toBe($admin->id)
        ->and($comment->visibility)->toBe(CommentVisibility::CustomerVisible)
        ->and($comment->body)->toBe($body);

    $freshComment = TicketComment::withoutGlobalScopes()->findOrFail($comment->id);
    $freshTicket = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($freshComment->ticket_id)->toBe($ticket->id)
        ->and($freshComment->author_user_id)->toBe($admin->id)
        ->and($freshComment->visibility)->toBe(CommentVisibility::CustomerVisible)
        ->and($freshComment->body)->toBe($body)
        ->and($freshTicket->status)->toBe(TicketStatus::InProgress)
        ->and($freshTicket->version)->toBe($originalVersion);
});

it('records a failed customer email without losing or duplicating the in-app notification', function () {
    config(['queue.default' => 'database']);

    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, ($this->makeAgent)($department));

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $admin);

    // Repeat past any backoff until retries are exhausted.
    foreach (range(1, 5) as $pass) {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--stop-when-empty' => true,
            '--memory' => 1024,
        ])->run();
        $this->travel(1)->hours();
    }

    $failedJob = DB::table('failed_jobs')->sole();
    $command = unserialize(json_decode($failedJob->payload, true)['data']['command']);

    expect($this->failingTransport->attempts)->toBe(3)
        ->and($command->notification)->toBeInstanceOf(CustomerTicketStatusChanged::class)
        ->and($command->channels)->toBe(['mail'])
        ->and($customerUser->notifications()->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});
