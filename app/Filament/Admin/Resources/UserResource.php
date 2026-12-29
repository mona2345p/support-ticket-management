<?php

namespace App\Filament\Admin\Resources;

use App\Actions\AssignApplicationRole;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\Department;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rule;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                TextInput::make('password')
                    ->password()
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->maxLength(255)
                    ->autocomplete('new-password')
                    ->helperText('Leave blank to keep the current password.')
                    ->columnSpanFull(),
                Select::make('role')
                    ->options(self::roleOptions())
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText(fn (?User $record): ?string => self::isCustomerUser($record)
                        ? 'Customer accounts cannot be converted to staff roles. Create a separate staff user account instead.'
                        : null),
                Select::make('department_ids')
                    ->label('Departments')
                    ->multiple()
                    ->options(fn (): array => self::departmentOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required()
                    ->rules(['array'])
                    ->nestedRecursiveRules([
                        'integer',
                        Rule::in(array_keys(self::departmentOptions())),
                    ])
                    ->visible(fn (Get $get, ?User $record): bool => $get('role') === AccessContext::ROLE_AGENT
                        && ! self::isCustomerUser($record))
                    ->helperText('Agents can only be assigned tickets in their departments.'),
                Toggle::make('active')
                    ->label('Active')
                    ->default(true)
                    ->live(),
                Callout::make('Open assigned tickets')
                    ->description(fn (Get $get, ?User $record): string => sprintf(
                        '%d open ticket(s) are assigned to this user. Reassign them separately, or explicitly confirm deactivation without reassignment.',
                        self::openAssignedTicketCount($record)
                    ))
                    ->color('warning')
                    ->visible(fn (Get $get, ?User $record): bool => self::requiresDeactivationConfirmation($record, $get('active')))
                    ->columnSpanFull(),
                Checkbox::make('confirm_deactivation_without_reassignment')
                    ->label(fn (Get $get, ?User $record): string => sprintf(
                        'I confirm deactivation without reassigning %d open ticket(s).',
                        self::openAssignedTicketCount($record)
                    ))
                    ->accepted(fn (Get $get, ?User $record): bool => self::requiresDeactivationConfirmation($record, $get('active')))
                    ->visible(fn (Get $get, ?User $record): bool => self::requiresDeactivationConfirmation($record, $get('active')))
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('roles.name')
                    ->label('Role')
                    ->badge()
                    ->placeholder('No role'),
                TextColumn::make('active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')
                    ->color(fn (bool $state): string => $state ? 'success' : 'danger'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        return [
            AccessContext::ROLE_ADMIN => AccessContext::ROLE_ADMIN,
            AccessContext::ROLE_SUPERVISOR => AccessContext::ROLE_SUPERVISOR,
            AccessContext::ROLE_AGENT => AccessContext::ROLE_AGENT,
            AccessContext::ROLE_CUSTOMER => AccessContext::ROLE_CUSTOMER,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function departmentOptions(): array
    {
        return Department::query()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public static function openAssignedTicketCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        return $user->assignedTickets()
            ->withoutGlobalScopes()
            ->whereIn('status', [
                TicketStatus::New->value,
                TicketStatus::InProgress->value,
                TicketStatus::PendingResponse->value,
            ])
            ->count();
    }

    public static function requiresDeactivationConfirmation(?User $record, mixed $active): bool
    {
        return $record instanceof User
            && $record->active
            && ! (bool) $active
            && self::openAssignedTicketCount($record) > 0;
    }

    private static function isCustomerUser(?User $record): bool
    {
        return $record instanceof User
            && app(AssignApplicationRole::class)->hasCustomerIdentity($record);
    }
}
