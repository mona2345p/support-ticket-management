<?php

namespace App\Filament\Customer\Widgets;

use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\Metrics\TicketMetrics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class CustomerTicketStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $context = AccessContext::current();

        return $context->isCustomer()
            && $context->isActive()
            && $context->isCustomerAccountActive();
    }

    protected function getStats(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        $summary = TicketMetrics::for($user)->summary();

        return [
            Stat::make('Total Tickets', $summary['total']),
            Stat::make('Open Tickets', $summary['open']),
            Stat::make('In Progress Tickets', $summary['in_progress']),
            Stat::make('Resolved Tickets', $summary['resolved']),
            Stat::make('Closed Tickets', $summary['closed']),
        ];
    }
}
