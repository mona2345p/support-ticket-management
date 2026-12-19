<?php

namespace App\Filament\Supervisor\Resources\TicketResource\RelationManagers;

use App\Filament\Concerns\HasTicketActivitiesRelationManager;
use Filament\Resources\RelationManagers\RelationManager;

class ActivitiesRelationManager extends RelationManager
{
    use HasTicketActivitiesRelationManager;

    protected static string $relationship = 'ticketActivities';

    protected static ?string $title = 'History';
}
