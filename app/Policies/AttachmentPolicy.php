<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\User;

final class AttachmentPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->canAccessRecords($this->contextFor($user));
    }

    public function view(User $user, Attachment $attachment): bool
    {
        $context = $this->contextFor($user);

        return $this->canAccessRecords($context)
            && $context->visibility()->canViewAttachment($attachment);
    }

    public function create(User $user, ?Ticket $ticket = null): bool
    {
        $context = $this->contextFor($user);

        if (! $this->canAccessRecords($context)) {
            return false;
        }

        return $ticket === null
            || $context->visibility()->canViewTicket($ticket);
    }

    public function download(User $user, Attachment $attachment): bool
    {
        return $this->view($user, $attachment);
    }

    public function update(User $user, Attachment $attachment): bool
    {
        return false;
    }

    public function delete(User $user, Attachment $attachment): bool
    {
        return false;
    }
}
