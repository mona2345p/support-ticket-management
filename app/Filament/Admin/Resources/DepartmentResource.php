<?php

namespace App\Filament\Admin\Resources;

use App\Actions\DeleteDepartment;
use App\Actions\ManageDepartmentMembership;
use App\Filament\Admin\Resources\DepartmentResource\Pages\CreateDepartment;
use App\Filament\Admin\Resources\DepartmentResource\Pages\EditDepartment;
use App\Filament\Admin\Resources\DepartmentResource\Pages\ListDepartments;
use App\Models\Department;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Select::make('supervisor_ids')
                    ->label('Supervisors')
                    ->multiple()
                    ->options(self::supervisorOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->rules(['array'])
                    ->nestedRecursiveRules([
                        'integer',
                        Rule::in(array_keys(self::supervisorOptions())),
                    ])
                    ->helperText('Only Supervisor users can be assigned to a department.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('supervisor_count')
                    ->label('Supervisors')
                    ->badge()
                    ->state(fn (Department $record): int => self::supervisorsQuery($record)->count()),
                TextColumn::make('supervisor_names')
                    ->label('Supervisor names')
                    ->state(fn (Department $record): string => self::supervisorsQuery($record)->pluck('name')->join(', ') ?: 'None')
                    ->wrap(),
                TextColumn::make('tickets_count')
                    ->label('Tickets')
                    ->counts('tickets')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->using(function (DeleteAction $action, Department $record): bool {
                        /** @var User $actor */
                        $actor = Auth::user();

                        try {
                            app(DeleteDepartment::class)->execute($record, $actor);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title(match (array_key_first($exception->errors())) {
                                    'tickets' => 'Department has tickets',
                                    'agents' => 'Department is an Agent\'s only department',
                                    default => 'Department was not deleted',
                                })
                                ->body($exception->getMessage())
                                ->send();

                            $action->halt();
                        }

                        return true;
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDepartments::route('/'),
            'create' => CreateDepartment::route('/create'),
            'edit' => EditDepartment::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function supervisorOptions(): array
    {
        return User::query()
            ->role(AccessContext::ROLE_SUPERVISOR)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, int>
     */
    public static function supervisorIds(Department $department): array
    {
        return self::supervisorsQuery($department)
            ->orderBy('name')
            ->pluck('id')
            ->map(static fn (int|string $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int|string>  $supervisorIds
     */
    public static function syncSupervisors(Department $department, array $supervisorIds, ?User $actor): void
    {
        $validIds = array_map('intval', array_keys(self::supervisorOptions()));
        $supervisorIds = array_values(array_unique(array_map('intval', $supervisorIds)));

        if (array_diff($supervisorIds, $validIds) !== []) {
            throw ValidationException::withMessages([
                'data.supervisor_ids' => 'Only Supervisor users can be assigned to departments.',
            ]);
        }

        $currentIds = self::supervisorIds($department);
        $removedIds = array_values(array_diff($currentIds, $supervisorIds));
        $addedIds = array_values(array_diff($supervisorIds, $currentIds));

        $action = app(ManageDepartmentMembership::class);

        foreach ($removedIds as $supervisorId) {
            $supervisor = User::query()->whereKey($supervisorId)->first();

            if (! $supervisor instanceof User) {
                continue;
            }

            $departmentIds = $supervisor->departments()
                ->pluck('departments.id')
                ->map(static fn (int|string $id): int => (int) $id)
                ->all();

            $action->execute(
                $supervisor,
                array_values(array_diff($departmentIds, [(int) $department->getKey()])),
                $actor
            );
        }

        foreach ($addedIds as $supervisorId) {
            $supervisor = User::query()->whereKey($supervisorId)->first();

            if (! $supervisor instanceof User) {
                continue;
            }

            $departmentIds = $supervisor->departments()
                ->pluck('departments.id')
                ->map(static fn (int|string $id): int => (int) $id)
                ->all();

            $action->execute(
                $supervisor,
                array_values(array_unique([...$departmentIds, (int) $department->getKey()])),
                $actor
            );
        }
    }

    private static function supervisorsQuery(Department $department): Builder
    {
        return User::query()
            ->role(AccessContext::ROLE_SUPERVISOR)
            ->whereHas(
                'departments',
                fn (Builder $query) => $query->whereKey($department->getKey())
            );
    }
}
