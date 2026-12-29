<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\TicketStatus;
use App\Events\TicketStatusChanged;
use App\Exceptions\TicketConcurrencyException;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\TicketPolicy;
use App\Support\Access\AccessContext;
use App\Support\History\TicketHistoryRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ChangeTicketStatus
{
    use TransactionalAction;

    private const TRANSITIONS = [
        TicketStatus::New->value => [
            TicketStatus::InProgress->value,
            TicketStatus::Resolved->value,
        ],
        TicketStatus::InProgress->value => [
            TicketStatus::PendingResponse->value,
            TicketStatus::Resolved->value,
        ],
        TicketStatus::PendingResponse->value => [
            TicketStatus::InProgress->value,
            TicketStatus::Resolved->value,
        ],
        TicketStatus::Resolved->value => [
            TicketStatus::Closed->value,
            TicketStatus::InProgress->value,
            TicketStatus::PendingResponse->value,
        ],
        TicketStatus::Closed->value => [
            TicketStatus::InProgress->value,
            TicketStatus::PendingResponse->value,
        ],
    ];

    /**
     * @return array<int, string>
     */
    public function allowedTargetStatuses(Ticket $ticket, User $actor): array
    {
        $context = new AccessContext($actor);

        if (! (new TicketPolicy($context))->changeStatus($actor, $ticket)) {
            return [];
        }

        return array_values(array_filter(
            self::TRANSITIONS[$ticket->status->value] ?? [],
            fn (string $status): bool => $this->canChangeFrom($ticket->status, $context)
                && ! (
                    $status === TicketStatus::InProgress->value
                    && $ticket->assignee_user_id === null
                )
        ));
    }

    public function execute(array $attributes, User $actor): Ticket
    {
        $validated = Validator::make($attributes, [
            'ticket_id' => ['required', 'integer', 'exists:tickets,id'],
            'status' => [
                'required',
                Rule::in(array_map(
                    static fn (TicketStatus $status): string => $status->value,
                    TicketStatus::cases()
                )),
            ],
            'expected_version' => ['required', 'integer', 'min:0'],
        ])->validate();

        return $this->executeTransaction(function () use ($validated, $actor): Ticket {
            $ticket = Ticket::withoutGlobalScopes()
                ->whereKey($validated['ticket_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $context = new AccessContext($actor);

            if (! (new TicketPolicy($context))->changeStatus($actor, $ticket)) {
                throw new AuthorizationException(
                    'You are not authorized to change this ticket status.'
                );
            }

            if ((int) $ticket->version !== (int) $validated['expected_version']) {
                throw new TicketConcurrencyException;
            }

            $previousStatus = $ticket->status;
            $targetStatus = TicketStatus::from($validated['status']);

            if ($previousStatus === $targetStatus) {
                throw ValidationException::withMessages([
                    'status' => 'The ticket is already in '.$targetStatus->value.' status.',
                ]);
            }

            if (! in_array(
                $targetStatus->value,
                self::TRANSITIONS[$previousStatus->value] ?? [],
                true
            )) {
                throw ValidationException::withMessages([
                    'status' => 'The status cannot change from '
                        .$previousStatus->value
                        .' to '.$targetStatus->value.'.',
                ]);
            }

            if (! $this->canChangeFrom($previousStatus, $context)) {
                throw new AuthorizationException(
                    'You are not authorized to change a ticket from '
                        .$previousStatus->value.' status.'
                );
            }

            if ($targetStatus === TicketStatus::InProgress && $ticket->assignee_user_id === null) {
                throw ValidationException::withMessages([
                    'status' => 'Assign an Agent before moving this ticket to In Progress.',
                ]);
            }

            $ticket->status = $targetStatus;

            $this->incrementTicketVersion($ticket);

            app(TicketHistoryRecorder::class)->record(
                $ticket,
                $actor,
                'status_changed',
                ['status' => $previousStatus->value],
                ['status' => $targetStatus->value],
            );

            event(new TicketStatusChanged(
                (int) $ticket->id,
                (int) $ticket->customer_id,
                (int) $ticket->department_id,
                $ticket->assignee_user_id !== null ? (int) $ticket->assignee_user_id : null,
                (int) $ticket->created_by_user_id,
                $previousStatus,
                $targetStatus,
                (int) $actor->id,
            ));

            return $ticket->refresh();
        });
    }

    /**
     * Agents work open tickets; Supervisors close and reopen finished ones.
     * TicketPolicy has already limited the actor to tickets in their scope.
     */
    private function canChangeFrom(TicketStatus $status, AccessContext $context): bool
    {
        if ($context->isAdmin()) {
            return true;
        }

        return match ($status) {
            TicketStatus::New,
            TicketStatus::InProgress,
            TicketStatus::PendingResponse => $context->isAgent(),
            TicketStatus::Resolved,
            TicketStatus::Closed => $context->isSupervisor(),
        };
    }
}
