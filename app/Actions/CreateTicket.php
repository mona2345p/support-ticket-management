<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CustomerAccountStatus;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\History\TicketHistoryRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CreateTicket
{
    use TransactionalAction;

    public function execute(array $attributes, User $actor): Ticket
    {
        $context = new AccessContext($actor);

        if (
            ! $context->isActive()
            || ! $actor->can('create-ticket')
            || (
                ! $context->isAdmin()
                && ! $context->isSupervisor()
                && ! $context->isAgent()
                && ! $context->isCustomer()
            )
        ) {
            throw new AuthorizationException(
                'You are not authorized to create tickets.'
            );
        }

        $validated = Validator::make($attributes, [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'priority' => [
                'required',
                Rule::in(array_map(
                    static fn (TicketPriority $priority): string => $priority->value,
                    TicketPriority::cases()
                )),
            ],
            'due_date' => ['required', 'date', 'after_or_equal:today'],
            'status' => ['sometimes', 'nullable', 'string'],
            'assignee_user_id' => ['sometimes', 'nullable', 'integer'],
        ])->validate();

        return $this->executeTransaction(function () use (
            $validated,
            $actor,
            $context
        ): Ticket {
            $department = Department::query()
                ->findOrFail($validated['department_id']);

            $departmentId = (int) $department->id;

            if (
                ($context->isSupervisor() || $context->isAgent())
                && ! in_array($departmentId, $context->departmentIds(), true)
            ) {
                throw new AuthorizationException(
                    'You cannot create tickets in this department.'
                );
            }

            $customer = Customer::withoutGlobalScopes()
                ->findOrFail($validated['customer_id']);

            $account = CustomerAccount::query()
                ->where('customer_id', $customer->id)
                ->where('status', CustomerAccountStatus::Active)
                ->first();

            if ($account === null) {
                throw new AuthorizationException(
                    'The customer account is not active.'
                );
            }

            if (
                $context->isCustomer()
                && (
                    ! $context->isCustomerAccountActive()
                    || (int) $account->user_id !== (int) $actor->id
                    || (int) $customer->id !== (int) $context->customerId()
                )
            ) {
                throw new AuthorizationException(
                    'Customers can only create tickets for themselves.'
                );
            }

            $assigneeId = $validated['assignee_user_id'] ?? null;

            if ($context->isAgent() && $assigneeId !== null) {
                throw new AuthorizationException(
                    'Agents cannot assign tickets.'
                );
            }

            if (
                $assigneeId !== null
                && ! $context->isAdmin()
                && ! $context->isSupervisor()
            ) {
                throw new AuthorizationException(
                    'You cannot assign this ticket.'
                );
            }

            if ($assigneeId !== null) {
                $assignee = User::query()->find($assigneeId);

                if (
                    $assignee === null
                    || ! $assignee->active
                    || ! $assignee->hasRole(AccessContext::ROLE_AGENT)
                    || ! $assignee->departments()
                        ->whereKey($departmentId)
                        ->exists()
                ) {
                    throw ValidationException::withMessages([
                        'assignee_user_id' => 'Choose an active Agent assigned to this department.',
                    ]);
                }
            }

            $status = TicketStatus::New;

            if (! $context->isCustomer()) {
                $requestedStatus = $validated['status']
                    ?? TicketStatus::New->value;

                $allowedStatuses = [
                    TicketStatus::New->value,
                    TicketStatus::InProgress->value,
                ];

                if (! in_array($requestedStatus, $allowedStatuses, true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Staff can create tickets with New or In Progress status only.',
                    ]);
                }

                $status = TicketStatus::from($requestedStatus);

                if ($status === TicketStatus::InProgress && $assigneeId === null) {
                    throw ValidationException::withMessages([
                        'status' => 'A ticket needs an assigned Agent to start as In Progress.',
                    ]);
                }
            }

            $ticket = new Ticket;

            $ticket->fill([
                'title' => $validated['title'],
                'description' => $validated['description'],
                'customer_id' => $customer->id,
                'department_id' => $departmentId,
                'due_date' => $validated['due_date'],
            ]);

            $ticket->forceFill([
                'status' => $status,
                'priority' => TicketPriority::from($validated['priority']),
                'assignee_user_id' => $assigneeId,
                'created_by_user_id' => $actor->id,
                'version' => 0,
            ]);

            $ticket->save();

            app(TicketHistoryRecorder::class)->record(
                $ticket,
                $actor,
                'created',
                null,
                [
                    'status' => $status->value,
                    'priority' => $ticket->priority->value,
                    'customer_id' => $customer->id,
                    'department_id' => $departmentId,
                ],
            );

            event(new TicketCreated(
                (int) $ticket->id,
                (int) $customer->id,
                $departmentId,
                (int) $actor->id,
                $ticket->priority
            ));

            if ($assigneeId !== null) {
                event(new TicketAssigned(
                    (int) $ticket->id,
                    $departmentId,
                    (int) $assigneeId,
                    (int) $actor->id
                ));
            }

            return $ticket->refresh();
        });
    }
}
