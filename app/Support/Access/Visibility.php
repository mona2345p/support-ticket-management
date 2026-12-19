<?php

namespace App\Support\Access;

use App\Enums\CommentVisibility;
use App\Enums\CustomerAccountStatus;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketComment;
use Illuminate\Database\Eloquent\Builder;

final class Visibility
{
    /**
     * @var list<string>
     */
    public const CUSTOMER_VISIBLE_TICKET_ACTIVITY_EVENTS = [
        'created',
        'status_changed',
    ];

    /**
     * @var list<string>
     */
    public const CUSTOMER_VISIBLE_TICKET_ACTIVITY_FIELDS = [
        'status',
    ];

    public function __construct(private readonly AccessContext $context) {}

    public function constrainDepartments(Builder $query): Builder
    {
        if ($this->context->isAdmin()) {
            return $query;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds === []
                ? $this->denyAll($query)
                : $query->whereIn('departments.id', $departmentIds);
        }

        return $query;
    }

    public function constrainTickets(Builder $query): Builder
    {
        if ($this->context->isAdmin()) {
            return $query;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds === []
                ? $this->denyAll($query)
                : $query->whereIn('department_id', $departmentIds);
        }

        if ($this->context->isAgent()) {
            $userId = $this->context->id();

            return $userId === null
                ? $this->denyAll($query)
                : $query->where('assignee_user_id', $userId);
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId === null
                ? $this->denyAll($query)
                : $query->where('customer_id', $customerId);
        }

        return $this->denyAll($query);
    }

    public function constrainCustomers(Builder $query): Builder
    {
        if ($this->context->isAdmin()) {
            return $query;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds === []
                ? $this->denyAll($query)
                : $query->whereHas('tickets', fn (Builder $tickets) => $tickets->whereIn('department_id', $departmentIds));
        }

        if ($this->context->isAgent()) {
            $userId = $this->context->id();

            return $userId === null
                ? $this->denyAll($query)
                : $query->whereHas('tickets', fn (Builder $tickets) => $tickets->where('assignee_user_id', $userId));
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId === null
                ? $this->denyAll($query)
                : $query->whereKey($customerId);
        }

        return $this->denyAll($query);
    }

    public function constrainCustomersForTicketCreation(Builder $query): Builder
    {
        if (! $this->context->isActive()) {
            return $this->denyAll($query);
        }

        if (! $this->context->isAdmin() && ! $this->context->isSupervisor() && ! $this->context->isAgent()) {
            return $this->denyAll($query);
        }

        if ($this->context->isSupervisor() && $this->context->departmentIds() === []) {
            return $this->denyAll($query);
        }

        return $query
            ->whereHas('customerAccount', fn (Builder $account) => $account->where('status', CustomerAccountStatus::Active))
            ->select(['customers.id', 'customers.name']);
    }

    public function constrainTicketComments(Builder $query): Builder
    {
        if ($this->context->isAdmin()) {
            return $query;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds === []
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->whereIn('department_id', $departmentIds));
        }

        if ($this->context->isAgent()) {
            $userId = $this->context->id();

            return $userId === null
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->where('assignee_user_id', $userId));
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId === null
                ? $this->denyAll($query)
                : $query->where('visibility', CommentVisibility::CustomerVisible->value)
                    ->whereHas('ticket', fn (Builder $ticket) => $ticket->where('customer_id', $customerId));
        }

        return $this->denyAll($query);
    }

    public function constrainTicketActivities(Builder $query): Builder
    {
        if ($this->context->isAdmin()) {
            return $query;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds === []
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->whereIn('department_id', $departmentIds));
        }

        if ($this->context->isAgent()) {
            $userId = $this->context->id();

            return $userId === null
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->where('assignee_user_id', $userId));
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId === null
                ? $this->denyAll($query)
                : $query->whereIn('event', self::CUSTOMER_VISIBLE_TICKET_ACTIVITY_EVENTS)
                    ->whereHas('ticket', fn (Builder $ticket) => $ticket->where('customer_id', $customerId));
        }

        return $this->denyAll($query);
    }

    public function constrainAttachments(Builder $query): Builder
    {
        if ($this->context->isAdmin()) {
            return $query;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds === []
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->whereIn('department_id', $departmentIds));
        }

        if ($this->context->isAgent()) {
            $userId = $this->context->id();

            return $userId === null
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->where('assignee_user_id', $userId));
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId === null
                ? $this->denyAll($query)
                : $query->whereHas('ticket', fn (Builder $ticket) => $ticket->where('customer_id', $customerId))
                    ->where(function (Builder $attachments): void {
                        $attachments->whereNull('ticket_comment_id')
                            ->orWhereHas('ticketComment', fn (Builder $comment) => $comment->where('visibility', CommentVisibility::CustomerVisible->value));
                    });
        }

        return $this->denyAll($query);
    }

    public function canViewTicket(Ticket $ticket): bool
    {
        if ($this->context->isAdmin()) {
            return true;
        }

        if ($this->context->isSupervisor()) {
            return in_array((int) $ticket->department_id, $this->context->departmentIds(), true);
        }

        if ($this->context->isAgent()) {
            return $ticket->assignee_user_id !== null && (int) $ticket->assignee_user_id === $this->context->id();
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId !== null && (int) $ticket->customer_id === $customerId;
        }

        return false;
    }

    public function canViewCustomer(Customer $customer): bool
    {
        if ($this->context->isAdmin()) {
            return true;
        }

        if ($this->context->isSupervisor()) {
            $departmentIds = $this->context->departmentIds();

            return $departmentIds !== []
                && $customer->tickets()->whereIn('department_id', $departmentIds)->exists();
        }

        if ($this->context->isAgent()) {
            $userId = $this->context->id();

            return $userId !== null
                && $customer->tickets()->where('assignee_user_id', $userId)->exists();
        }

        if ($this->context->isCustomer()) {
            $customerId = $this->context->customerId();

            return $customerId !== null && (int) $customer->getKey() === $customerId;
        }

        return false;
    }

    public function canViewTicketComment(TicketComment $comment): bool
    {
        if ($this->context->isCustomer()) {
            return $comment->visibility === CommentVisibility::CustomerVisible
                && $comment->ticket !== null
                && $this->canViewTicket($comment->ticket);
        }

        if ($this->context->isAdmin() || $this->context->isSupervisor() || $this->context->isAgent()) {
            return $comment->ticket !== null && $this->canViewTicket($comment->ticket);
        }

        return false;
    }

    public function canViewTicketActivity(TicketActivity $activity): bool
    {
        if ($activity->ticket === null || ! $this->canViewTicket($activity->ticket)) {
            return false;
        }

        if ($this->context->isCustomer()) {
            return in_array($activity->event, self::CUSTOMER_VISIBLE_TICKET_ACTIVITY_EVENTS, true);
        }

        return $this->context->isAdmin() || $this->context->isSupervisor() || $this->context->isAgent();
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    public function sanitizeTicketActivityPayload(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        if (! $this->context->isCustomer()) {
            return $payload;
        }

        $filtered = array_intersect_key($payload, array_flip(self::CUSTOMER_VISIBLE_TICKET_ACTIVITY_FIELDS));

        return $filtered === [] ? null : $filtered;
    }

    public function canViewAttachment(Attachment $attachment): bool
    {
        if ($this->context->isAdmin()) {
            return true;
        }

        if (! $this->context->isSupervisor() && ! $this->context->isAgent() && ! $this->context->isCustomer()) {
            return false;
        }

        if ($attachment->ticket === null || ! $this->canViewTicket($attachment->ticket)) {
            return false;
        }

        if ($this->context->isCustomer() && $attachment->ticket_comment_id !== null) {
            return $attachment->ticketComment?->visibility === CommentVisibility::CustomerVisible;
        }

        return true;
    }

    private function denyAll(Builder $query): Builder
    {
        return $query->whereRaw('1 = 0');
    }
}
