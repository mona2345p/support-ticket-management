<?php

namespace App\Filament\Agent\Widgets;

use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\Metrics\TicketMetrics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class AssignedTicketStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AccessContext::current()->isAgent();
    }

    protected function getStats(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        $summary = TicketMetrics::for($user)->summary();

        return [
            Stat::make('Assigned Tickets', $summary['total']),
            Stat::make('Open Tickets', $summary['open']),
            Stat::make('Overdue Tickets', $summary['overdue']),
            Stat::make('Resolved Tickets', $summary['resolved']),
        ];
    }
}
