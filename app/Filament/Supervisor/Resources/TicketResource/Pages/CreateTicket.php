<?php

namespace App\Filament\Supervisor\Resources\TicketResource\Pages;

use App\Actions\CreateTicket as CreateTicketAction;
use App\Filament\Supervisor\Resources\TicketResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(CreateTicketAction::class)->execute($data, Auth::user());
    }
}
