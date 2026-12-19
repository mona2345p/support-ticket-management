<?php

namespace App\Filament\Agent\Resources\TicketResource\Pages;

use App\Filament\Agent\Resources\TicketResource;
use App\Filament\Concerns\HasStaffTicketPageActions;
use Filament\Resources\Pages\ViewRecord;

class ViewTicket extends ViewRecord
{
    use HasStaffTicketPageActions;

    protected static string $resource = TicketResource::class;
}
