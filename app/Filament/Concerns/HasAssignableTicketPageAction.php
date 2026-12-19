<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;

trait HasAssignableTicketPageAction
{
    public function assign_ticketAction(): Action
    {
        return static::getResource()::assignTicketAction();
    }
}
