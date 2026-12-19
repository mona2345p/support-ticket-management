<?php

namespace App\Filament\Customer\Resources\TicketResource\Pages;

use App\Actions\CreateTicket as CreateTicketAction;
use App\Filament\Customer\Resources\TicketResource;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();
        $context = $user instanceof User ? new AccessContext($user) : null;
        $customerId = $context?->customerId();

        if ($customerId === null) {
            throw ValidationException::withMessages([
                'department_id' => 'Your customer account must be active before you can submit a ticket.',
            ]);
        }

        $data['customer_id'] = $customerId;

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        return app(CreateTicketAction::class)->execute($data, Auth::user());
    }
}
