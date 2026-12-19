<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;

trait HasStaffTicketPageActions
{
    public function replyAction(): Action
    {
        return static::getResource()::replyAction();
    }

    public function internal_noteAction(): Action
    {
        return static::getResource()::internalNoteAction();
    }

    public function attachmentAction(): Action
    {
        return static::getResource()::attachmentAction();
    }

    public function change_statusAction(): Action
    {
        return static::getResource()::changeStatusAction();
    }
}
