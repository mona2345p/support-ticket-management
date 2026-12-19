<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CommentVisibility;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Policies\TicketCommentPolicy;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;

final class AddInternalNote
{
    use TransactionalAction;

    public function execute(array $attributes, User $actor): TicketComment
    {
        $validated = Validator::make($attributes, [
            'ticket_id' => ['required', 'integer', 'exists:tickets,id'],
            'body' => ['required', 'string'],
        ])->validate();

        return $this->executeTransaction(function () use ($validated, $actor): TicketComment {
            $ticket = Ticket::withoutGlobalScopes()
                ->findOrFail($validated['ticket_id']);

            $context = new AccessContext($actor);

            if (
                ! $context->isActive()
                || (
                    ! $context->isAdmin()
                    && ! $context->isSupervisor()
                    && ! $context->isAgent()
                )
                || ! (new TicketCommentPolicy($context))->create($actor, $ticket)
            ) {
                throw new AuthorizationException(
                    'You are not authorized to add an internal note to this ticket.'
                );
            }

            $note = new TicketComment;

            $note->forceFill([
                'ticket_id' => $ticket->id,
                'author_user_id' => $actor->id,
                'visibility' => CommentVisibility::InternalNote,
                'body' => $validated['body'],
            ]);

            $note->save();

            return $note->refresh();
        });
    }
}
