<?php

use App\Enums\TicketStatus;
use App\Filament\Agent\Pages\MyTickets;
use App\Filament\Agent\Widgets\MyTicketStats;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeAgent = function (): User {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole('Agent');

        return $user;
    };

    $this->makeMyTicketsFixture = function (): array {
        $department = Department::factory()->create();
        $customer = Customer::factory()->create();
        $agent = ($this->makeAgent)();
        $otherAgent = ($this->makeAgent)();

        $agent->departments()->attach($department);
        $otherAgent->departments()->attach($department);

        $makeTicket = function (
            string $title,
            TicketStatus $status,
            ?User $assignee,
            ?string $dueDate = null
        ) use ($agent, $customer, $department): Ticket {
            return Ticket::factory()->create([
                'title' => $title,
                'customer_id' => $customer->id,
                'department_id' => $department->id,
                'assignee_user_id' => $assignee?->id,
                'status' => $status,
                'due_date' => $dueDate ?? now()->addDays(5)->toDateString(),
                'created_by_user_id' => $agent->id,
            ]);
        };

        $ownTickets = [
            $makeTicket('Own New', TicketStatus::New, $agent),
            $makeTicket('Own In Progress', TicketStatus::InProgress, $agent),
            $makeTicket('Own Pending Response', TicketStatus::PendingResponse, $agent),
            $makeTicket('Own Resolved', TicketStatus::Resolved, $agent),
            $makeTicket('Own Closed', TicketStatus::Closed, $agent),
            $makeTicket('Own Overdue', TicketStatus::InProgress, $agent, now()->subDay()->toDateString()),
        ];

        $otherTickets = [
            $makeTicket('Other Agent New', TicketStatus::New, $otherAgent),
            $makeTicket('Other Agent Overdue', TicketStatus::InProgress, $otherAgent, now()->subDay()->toDateString()),
            $makeTicket('Other Agent Resolved', TicketStatus::Resolved, $otherAgent),
            $makeTicket('Unassigned New', TicketStatus::New, null),
            $makeTicket('Unassigned Overdue', TicketStatus::InProgress, null, now()->subDay()->toDateString()),
        ];

        return [$agent, $ownTickets, $otherTickets];
    };
});

it('shows only the signed-in Agent own tickets on My Tickets', function () {
    [$agent, $ownTickets, $otherTickets] = ($this->makeMyTicketsFixture)();

    $this->actingAs($agent);

    Livewire::test(MyTickets::class)
        ->assertOk()
        ->assertCanSeeTableRecords($ownTickets)
        ->assertCanNotSeeTableRecords($otherTickets)
        ->assertCountTableRecords(count($ownTickets));
});

it('shows statistics scoped to the signed-in Agent on My Tickets', function () {
    [$agent] = ($this->makeMyTicketsFixture)();

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(MyTicketStats::class)
        ->assertSee('My Total Tickets')
        ->assertSee('6')
        ->assertSee('My Open Tickets')
        ->assertSee('4')
        ->assertSee('My Overdue Tickets')
        ->assertSee('1')
        ->assertSee('My Resolved Tickets')
        ->assertSee('1')
        ->assertSee('My Closed Tickets')
        ->assertSee('1');
});

function extractMyTicketsStats(string $html): array
{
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
