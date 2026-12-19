<?php

namespace App\Filament\Agent\Resources;

use App\Enums\CustomerAccountStatus;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Filament\Agent\Resources\TicketResource\Pages\CreateTicket as CreateTicketPage;
use App\Filament\Agent\Resources\TicketResource\Pages\ListTickets;
use App\Filament\Agent\Resources\TicketResource\Pages\ViewTicket;
use App\Filament\Agent\Resources\TicketResource\RelationManagers\ActivitiesRelationManager;
use App\Filament\Concerns\HasStaffTicketActions;
use App\Models\Customer;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class TicketResource extends Resource
{
    use HasStaffTicketActions;

    protected static ?string $model = Ticket::class;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('title')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Textarea::make('description')
                    ->required()
                    ->rows(5)
                    ->columnSpanFull(),
                Select::make('customer_id')
                    ->label('Customer')
                    ->options(fn (): array => self::activeCustomerOptions())
                    ->getSearchResultsUsing(fn (string $search): array => self::activeCustomerOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::activeCustomerLabel($value))
                    ->searchable()
                    ->required(),
                Select::make('department_id')
                    ->label('Department')
                    ->relationship(
                        name: 'department',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->whereIn('departments.id', self::agentDepartmentIds())
                    )
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('priority')
                    ->options(self::priorityOptions())
                    ->required()
                    ->native(false),
                DatePicker::make('due_date')
                    ->required()
                    ->native(false)
                    ->minDate(now()->toDateString()),
                Select::make('status')
                    ->options(self::statusOptions())
                    ->required()
                    ->default(TicketStatus::New->value)
                    ->native(false),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                self::staffTicketActions(),
                TextEntry::make('title')
                    ->columnSpanFull(),
                TextEntry::make('description')
                    ->columnSpanFull(),
                TextEntry::make('customer.name')
                    ->label('Customer'),
                TextEntry::make('department.name')
                    ->label('Department'),
                TextEntry::make('priority')
                    ->badge(),
                TextEntry::make('status')
                    ->badge(),
                TextEntry::make('assignee.name')
                    ->label('Assignee')
                    ->placeholder('Unassigned'),
                TextEntry::make('due_date')
                    ->date(),
                TextEntry::make('creator.name')
                    ->label('Created by'),
                TextEntry::make('created_at')
                    ->dateTime(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->limit(50),
                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('department.name')
                    ->label('Department')
                    ->sortable(),
                TextColumn::make('priority')
                    ->badge()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('assignee.name')
                    ->label('Assignee')
                    ->placeholder('Unassigned')
                    ->sortable(),
                TextColumn::make('due_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ActivitiesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'create' => CreateTicketPage::route('/create'),
            'view' => ViewTicket::route('/{record}'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function priorityOptions(): array
    {
        return collect(TicketPriority::cases())
            ->mapWithKeys(fn (TicketPriority $priority): array => [$priority->value => $priority->value])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            TicketStatus::New->value => TicketStatus::New->value,
            TicketStatus::InProgress->value => TicketStatus::InProgress->value,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function activeCustomerOptions(?string $search = null): array
    {
        return Customer::query()
            ->withoutGlobalScopes()
            ->select(['customers.id', 'customers.name'])
            ->whereHas('customerAccount', fn (Builder $query) => $query->where('status', CustomerAccountStatus::Active))
            ->when(filled($search), fn (Builder $query) => $query->where('customers.name', 'like', '%'.$search.'%'))
            ->orderBy('customers.name')
            ->limit(50)
            ->pluck('customers.name', 'customers.id')
            ->all();
    }

    public static function activeCustomerLabel(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        return Customer::query()
            ->withoutGlobalScopes()
            ->select(['customers.id', 'customers.name'])
            ->whereKey($value)
            ->whereHas('customerAccount', fn (Builder $query) => $query->where('status', CustomerAccountStatus::Active))
            ->value('customers.name');
    }

    /**
     * @return array<int, int>
     */
    private static function agentDepartmentIds(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        return (new AccessContext($user))->departmentIds();
    }
}
