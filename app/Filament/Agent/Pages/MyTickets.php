<?php

namespace App\Filament\Agent\Pages;

use App\Filament\Agent\Resources\TicketResource;
use App\Filament\Agent\Widgets\MyTicketStats;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Actions\ViewAction;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class MyTickets extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationLabel = 'My Tickets';

    protected static ?string $title = 'My Tickets';

    protected string $view = 'filament.agent.pages.my-tickets';

    protected function getHeaderWidgets(): array
    {
        return [
            MyTicketStats::class,
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getTableQuery())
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
                ViewAction::make()
                    ->url(fn (Ticket $record): string => TicketResource::getUrl('view', ['record' => $record])),
            ]);
    }

    protected function getTableQuery(): Builder
    {
        $user = Auth::user();
        $query = Ticket::query();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        $context = new AccessContext($user);

        if (! $context->isAgent()) {
            return $query->whereRaw('1 = 0');
        }

        return $context->visibility()->constrainTickets($query);
    }
}
