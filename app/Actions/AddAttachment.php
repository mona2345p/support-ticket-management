<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Policies\AttachmentPolicy;
use App\Policies\TicketCommentPolicy;
use App\Support\Access\AccessContext;
use App\Support\Attachments\AttachmentValidator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class AddAttachment
{
    use TransactionalAction;

    public function __construct(
        private readonly AttachmentValidator $attachmentValidator
    ) {}

    public function execute(array $attributes, User $actor): Attachment
    {
        $validated = Validator::make($attributes, [
            'file' => ['required', 'file'],
            'ticket_id' => ['required', 'integer', 'exists:tickets,id'],
            'ticket_comment_id' => ['sometimes', 'nullable', 'integer'],
        ])->validate();

        return $this->executeTransaction(function () use ($validated, $actor): Attachment {
            $ticket = Ticket::withoutGlobalScopes()
                ->findOrFail($validated['ticket_id']);

            $context = new AccessContext($actor);

            if (! (new AttachmentPolicy($context))->create($actor, $ticket)) {
                throw new AuthorizationException(
                    'You are not authorized to attach files to this ticket.'
                );
            }

            $comment = null;

            if (($validated['ticket_comment_id'] ?? null) !== null) {
                $comment = TicketComment::withoutGlobalScopes()
                    ->find((int) $validated['ticket_comment_id']);

                if (
                    $comment === null
                    || (int) $comment->ticket_id !== (int) $ticket->id
                    || ! (new TicketCommentPolicy($context))->view($actor, $comment)
                ) {
                    throw new AuthorizationException(
                        'You are not authorized to attach files to this comment.'
                    );
                }
            }

            $metadata = $this->attachmentValidator->validate($validated['file']);
            $storageKey = 'attachments/'.$ticket->id.'/'.Str::uuid().'.'.$metadata['extension'];
            $storedKey = null;

            try {
                $storedKey = Storage::disk('private')->putFileAs(
                    dirname($storageKey),
                    $validated['file'],
                    basename($storageKey)
                );

                if (! is_string($storedKey) || $storedKey === '') {
                    throw new RuntimeException('Unable to store the attachment.');
                }

                $attachment = new Attachment;

                $attachment->forceFill([
                    'ticket_id' => $ticket->id,
                    'ticket_comment_id' => $comment?->id,
                    'uploader_user_id' => $actor->id,
                    'storage_key' => $storedKey,
                    'original_name' => $metadata['original_name'],
                    'mime_type' => $metadata['mime_type'],
                    'size_bytes' => $metadata['size_bytes'],
                    'uploaded_at' => now(),
                ]);

                $attachment->save();

                return $attachment->refresh();
            } catch (Throwable $exception) {
                if (is_string($storedKey) && $storedKey !== '') {
                    Storage::disk('private')->delete($storedKey);
                }

                throw $exception;
            }
        });
    }
}
