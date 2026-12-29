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
                    $rows[$workload['id']] = [
                        'id' => $workload['id'],
                        'name' => $workload['name'],
                        'open' => $workload['open'],
                        'resolved' => 0,
                        'closed' => 0,
                    ];
                }

                foreach ($metrics->performance() as $performance) {
                    $rows[$performance['id']] ??= [
                        'id' => $performance['id'],
                        'name' => $performance['name'],
                        'open' => 0,
                        'resolved' => 0,
                        'closed' => 0,
                    ];

                    $rows[$performance['id']]['resolved'] = $performance['resolved'];
                    $rows[$performance['id']]['closed'] = $performance['closed'];
                }

                usort($rows, static function (array $left, array $right): int {
                    return strcmp($left['name'], $right['name']) ?: ($left['id'] <=> $right['id']);
                });

                return $rows;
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
