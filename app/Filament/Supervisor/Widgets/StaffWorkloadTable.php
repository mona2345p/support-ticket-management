<?php

namespace App\Filament\Supervisor\Widgets;

use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\Metrics\TicketMetrics;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Auth;

class StaffWorkloadTable extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AccessContext::current()->isSupervisor();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Staff Workload')
            ->records(function (): array {
                $user = Auth::user();

                if (! $user instanceof User) {
                    return [];
                }

                $metrics = TicketMetrics::for($user);
                $rows = [];

                foreach ($metrics->workload() as $workload) {
                    $rows[$workload['name']] = [
                        'name' => $workload['name'],
                        'open' => $workload['open'],
                        'resolved' => 0,
                        'closed' => 0,
                    ];
                }

                foreach ($metrics->performance() as $performance) {
                    $rows[$performance['name']] ??= [
                        'name' => $performance['name'],
                        'open' => 0,
                        'resolved' => 0,
                        'closed' => 0,
                    ];

                    $rows[$performance['name']]['resolved'] = $performance['resolved'];
                    $rows[$performance['name']]['closed'] = $performance['closed'];
                }

                ksort($rows);

                return array_values($rows);
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Staff'),
                TextColumn::make('open')
                    ->label('Open Tickets')
                    ->badge(),
                TextColumn::make('resolved')
                    ->label('Resolved Tickets')
                    ->badge(),
                TextColumn::make('closed')
                    ->label('Closed Tickets')
                    ->badge(),
            ]);
    }
}
