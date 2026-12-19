<?php

namespace App\Filament\Supervisor\Resources\TicketResource\Pages;

use App\Filament\Concerns\HasAssignableTicketPageAction;
use App\Filament\Concerns\HasStaffTicketPageActions;
use App\Filament\Supervisor\Resources\TicketResource;
use Filament\Resources\Pages\ViewRecord;

class ViewTicket extends ViewRecord
{
    use HasAssignableTicketPageAction;
    use HasStaffTicketPageActions;

    protected static string $resource = TicketResource::class;
}
