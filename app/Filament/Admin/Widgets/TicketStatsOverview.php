<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\Metrics\TicketMetrics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class TicketStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AccessContext::current()->isAdmin();
    }

    protected function getStats(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        $metrics = TicketMetrics::for($user);
        $summary = $metrics->summary();
        $status = $metrics->statusCounts();
        $priority = $metrics->priorityCounts();

        return [
            Stat::make('Total Tickets', $summary['total']),
            Stat::make('Open Tickets', $summary['open']),
            Stat::make('Overdue Tickets', $summary['overdue']),
            Stat::make('Unassigned Tickets', $summary['unassigned']),
            Stat::make('New Tickets', $status[TicketStatus::New->value]),
            Stat::make('In Progress Tickets', $status[TicketStatus::InProgress->value]),
            Stat::make('Pending Response Tickets', $status[TicketStatus::PendingResponse->value]),
            Stat::make('Resolved Tickets', $status[TicketStatus::Resolved->value]),
            Stat::make('Closed Tickets', $status[TicketStatus::Closed->value]),
            Stat::make('High Priority Tickets', $priority[TicketPriority::High->value]),
            Stat::make('Urgent Priority Tickets', $priority[TicketPriority::Urgent->value]),
            Stat::make('Medium Priority Tickets', $priority[TicketPriority::Medium->value]),
            Stat::make('Low Priority Tickets', $priority[TicketPriority::Low->value]),
        ];
    }
}
