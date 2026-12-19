<?php

namespace App\Filament\Admin\Resources\TicketResource\Pages;

use App\Filament\Admin\Resources\TicketResource;
use App\Filament\Concerns\HasAssignableTicketPageAction;
use App\Filament\Concerns\HasStaffTicketPageActions;
use Filament\Resources\Pages\ViewRecord;

class ViewTicket extends ViewRecord
{
    use HasAssignableTicketPageAction;
    use HasStaffTicketPageActions;

    protected static string $resource = TicketResource::class;
}
