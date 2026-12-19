<?php

namespace App\Filament\Customer\Resources\TicketResource\Pages;

use App\Filament\Customer\Resources\TicketResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewTicket extends ViewRecord
{
    protected static string $resource = TicketResource::class;

    public function replyAction(): Action
    {
        return static::getResource()::replyAction();
    }

    public function attachmentAction(): Action
    {
        return static::getResource()::attachmentAction();
    }
}
