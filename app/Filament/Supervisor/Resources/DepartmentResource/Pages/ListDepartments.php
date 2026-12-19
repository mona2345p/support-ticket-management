<?php

namespace App\Filament\Supervisor\Resources\DepartmentResource\Pages;

use App\Filament\Supervisor\Resources\DepartmentResource;
use Filament\Resources\Pages\ListRecords;

class ListDepartments extends ListRecords
{
    protected static string $resource = DepartmentResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
