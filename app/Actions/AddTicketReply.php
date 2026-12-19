<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CommentVisibility;
use App\Events\CustomerVisibleReplyAdded;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Policies\TicketCommentPolicy;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;

final class AddTicketReply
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

            if (! (new TicketCommentPolicy($context))->create($actor, $ticket)) {
                throw new AuthorizationException(
                    'You are not authorized to reply to this ticket.'
                );
            }

            $comment = new TicketComment;

            $comment->forceFill([
                'ticket_id' => $ticket->id,
                'author_user_id' => $actor->id,
                'visibility' => CommentVisibility::CustomerVisible,
                'body' => $validated['body'],
            ]);

            $comment->save();
            $comment->refresh();

            event(new CustomerVisibleReplyAdded(
                (int) $ticket->id,
                (int) $comment->id,
                (int) $ticket->customer_id,
                $ticket->assignee_user_id !== null ? (int) $ticket->assignee_user_id : null,
                (int) $actor->id,
                $comment->created_at
            ));

            return $comment;
        });
    }
}
