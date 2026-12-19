<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Events\TicketAssigned;
use App\Exceptions\TicketConcurrencyException;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\TicketPolicy;
use App\Support\Access\AccessContext;
use App\Support\History\TicketHistoryRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AssignTicket
{
    use TransactionalAction;

    public function execute(array $attributes, User $actor): Ticket
    {
        $validated = Validator::make($attributes, [
            'ticket_id' => ['required', 'integer', 'exists:tickets,id'],
            'assignee_user_id' => ['required', 'integer', 'exists:users,id'],
            'expected_version' => ['required', 'integer', 'min:0'],
        ])->validate();

        return $this->executeTransaction(function () use ($validated, $actor): Ticket {
            $ticket = Ticket::withoutGlobalScopes()
                ->whereKey($validated['ticket_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $context = new AccessContext($actor);

            if (! (new TicketPolicy($context))->assign($actor, $ticket)) {
                throw new AuthorizationException(
                    'You are not authorized to assign this ticket.'
                );
            }

            if ((int) $ticket->version !== (int) $validated['expected_version']) {
                throw new TicketConcurrencyException;
            }

            $assignee = User::query()
                ->whereKey($validated['assignee_user_id'])
                ->firstOrFail();

            $this->assertEligibleAssignee($assignee, $ticket);

            $previousAssigneeId = $ticket->assignee_user_id !== null
                ? (int) $ticket->assignee_user_id
                : null;
            $newAssigneeId = (int) $assignee->id;

            if ($previousAssigneeId === $newAssigneeId) {
                return $ticket;
            }

            $ticket->assignee_user_id = $newAssigneeId;
            $this->incrementTicketVersion($ticket);

            app(TicketHistoryRecorder::class)->record(
                $ticket,
                $actor,
                'assignment_changed',
                ['assignee_user_id' => $previousAssigneeId],
                ['assignee_user_id' => $newAssigneeId],
            );

            event(new TicketAssigned(
                (int) $ticket->id,
                (int) $ticket->department_id,
                $newAssigneeId,
                (int) $actor->id,
            ));

            return $ticket->refresh();
        });
    }

    private function assertEligibleAssignee(User $assignee, Ticket $ticket): void
    {
        $isEligibleAgent = $assignee->active
            && $assignee->hasRole(AccessContext::ROLE_AGENT)
            && $assignee->departments()->whereKey($ticket->department_id)->exists();

        if (! $isEligibleAgent) {
            throw ValidationException::withMessages([
                'assignee_user_id' => 'The selected assignee must be an active Agent in the ticket department.',
            ]);
        }
    }
}
