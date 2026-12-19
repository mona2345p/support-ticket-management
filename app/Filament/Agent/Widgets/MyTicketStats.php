<?php

namespace App\Filament\Agent\Widgets;

use App\Enums\TicketStatus;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class MyTicketStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $user = Auth::user();
        $query = Ticket::query();

        if (! $user instanceof User) {
            $query->whereRaw('1 = 0');
        } else {
            $context = new AccessContext($user);

            if (! $context->isAgent()) {
                $query->whereRaw('1 = 0');
            } else {
                $context->visibility()->constrainTickets($query);
            }
        }

        $assigned = (clone $query)->count();

        $open = (clone $query)
            ->whereIn('status', [
                TicketStatus::New,
                TicketStatus::InProgress,
                TicketStatus::PendingResponse,
            ])
            ->count();

        $overdue = (clone $query)
            ->whereDate('due_date', '<', today())
            ->whereNotIn('status', [TicketStatus::Resolved, TicketStatus::Closed])
            ->count();

        $resolved = (clone $query)->where('status', TicketStatus::Resolved)->count();
        $closed = (clone $query)->where('status', TicketStatus::Closed)->count();

        return [
            Stat::make('My Total Tickets', $assigned),
            Stat::make('My Open Tickets', $open),
            Stat::make('My Overdue Tickets', $overdue),
            Stat::make('My Resolved Tickets', $resolved),
            Stat::make('My Closed Tickets', $closed),
        ];
    }
}
