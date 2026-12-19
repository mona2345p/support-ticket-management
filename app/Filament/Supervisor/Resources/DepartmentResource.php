<?php

namespace App\Filament\Supervisor\Resources;

use App\Filament\Supervisor\Resources\DepartmentResource\Pages\ListDepartments;
use App\Models\Department;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        $context = new AccessContext($user);

        if (! $context->isActive() || ! $context->isSupervisor()) {
            return $query->whereRaw('1 = 0');
        }

        $departmentIds = $context->departmentIds();

        return $departmentIds === []
            ? $query->whereRaw('1 = 0')
            : $query->whereIn('departments.id', $departmentIds);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDepartments::route('/'),
        ];
    }
}
