<?php

namespace App\Support\Metrics;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Scopes\VisibleTicketScope;
use App\Support\Access\AccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

final class TicketMetrics
{
    /**
     * @var array<string, int>|null
     */
    private ?array $statusCounts = null;

    private function __construct(private readonly AccessContext $context) {}

    public static function for(User $user): self
    {
        return new self(new AccessContext($user));
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $status = $this->statusCounts();
        $query = $this->query();

        return [
            'total' => array_sum($status),
            'open' => $status[TicketStatus::New->value]
                + $status[TicketStatus::InProgress->value]
                + $status[TicketStatus::PendingResponse->value],
            'overdue' => (clone $query)
                ->whereDate('due_date', '<', today())
                ->whereNotIn('status', [TicketStatus::Resolved, TicketStatus::Closed])
                ->count(),
            'unassigned' => (clone $query)->whereNull('assignee_user_id')->count(),
            'resolved' => $status[TicketStatus::Resolved->value],
            'closed' => $status[TicketStatus::Closed->value],
            'in_progress' => $status[TicketStatus::InProgress->value],
        ];
    }

    /**
     * @return array<string, int>
     */
    public function statusCounts(): array
    {
        if ($this->statusCounts !== null) {
            return $this->statusCounts;
        }

        $counts = array_fill_keys(
            array_map(static fn (TicketStatus $status): string => $status->value, TicketStatus::cases()),
            0,
        );

        $rows = $this->query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $status = $row->getAttribute('status');

            if ($status instanceof TicketStatus) {
                $counts[$status->value] = (int) $row->getAttribute('aggregate');
            }
        }

        return $this->statusCounts = $counts;
    }

    /**
     * @return array<string, int>
     */
    public function priorityCounts(): array
    {
        $counts = array_fill_keys(
            array_map(static fn (TicketPriority $priority): string => $priority->value, TicketPriority::cases()),
            0,
        );

        $rows = $this->query()
            ->selectRaw('priority, COUNT(*) as aggregate')
            ->groupBy('priority')
            ->get();

        foreach ($rows as $row) {
            $priority = $row->getAttribute('priority');

            if ($priority instanceof TicketPriority) {
                $counts[$priority->value] = (int) $row->getAttribute('aggregate');
            }
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    public function departmentCounts(): array
    {
        $rows = $this->query()
            ->selectRaw('department_id, COUNT(*) as aggregate')
            ->groupBy('department_id')
            ->get();

        $names = Department::query()
            ->whereIn('id', $rows->pluck('department_id'))
            ->pluck('name', 'id');

        $counts = [];

        foreach ($rows as $row) {
            $name = $names[(int) $row->getAttribute('department_id')] ?? null;

            if ($name !== null) {
                $counts[$name] = (int) $row->getAttribute('aggregate');
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @return list<array{id: int, name: string, open: int}>
     */
    public function workload(): array
    {
        $rows = $this->query()
            ->whereNotNull('assignee_user_id')
            ->whereIn('status', [TicketStatus::New, TicketStatus::InProgress, TicketStatus::PendingResponse])
            ->selectRaw('assignee_user_id, COUNT(*) as aggregate')
            ->groupBy('assignee_user_id')
            ->get();

        $names = User::query()
            ->whereIn('id', $rows->pluck('assignee_user_id'))
            ->pluck('name', 'id');

        $workload = $rows->map(fn ($row): array => [
            'id' => (int) $row->getAttribute('assignee_user_id'),
            'name' => (string) ($names[(int) $row->getAttribute('assignee_user_id')] ?? ''),
            'open' => (int) $row->getAttribute('aggregate'),
        ])->all();

        usort($workload, static function (array $left, array $right): int {
            return ($right['open'] <=> $left['open']) ?: strcmp($left['name'], $right['name']);
        });

        return $workload;
    }

    /**
     * @return list<array{id: int, name: string, resolved: int, closed: int}>
     */
    public function performance(): array
    {
        $resolved = $this->assigneeCounts(TicketStatus::Resolved);
        $closed = $this->assigneeCounts(TicketStatus::Closed);

        $ids = $resolved->keys()
            ->merge($closed->keys())
            ->unique()
            ->values();

        $names = User::query()
            ->whereIn('id', $ids)
            ->pluck('name', 'id');

        $performance = $ids->map(fn (int $id): array => [
            'id' => $id,
            'name' => (string) ($names[$id] ?? ''),
            'resolved' => (int) ($resolved[$id] ?? 0),
            'closed' => (int) ($closed[$id] ?? 0),
        ])->all();

        usort($performance, static function (array $left, array $right): int {
            return (($right['resolved'] + $right['closed']) <=> ($left['resolved'] + $left['closed']))
                ?: strcmp($left['name'], $right['name']);
        });

        return $performance;
    }

    /**
     * @return Collection<int, int>
     */
    private function assigneeCounts(TicketStatus $status): Collection
    {
        return $this->query()
            ->where('status', $status)
            ->whereNotNull('assignee_user_id')
            ->selectRaw('assignee_user_id, COUNT(*) as aggregate')
            ->groupBy('assignee_user_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                (int) $row->getAttribute('assignee_user_id') => (int) $row->getAttribute('aggregate'),
            ]);
    }

    /**
     * The ticket scope stays enforced; it only shares this context's lookups when the subject is the authenticated user.
     */
    private function query(): Builder
    {
        $query = Ticket::query();

        if (Auth::user()?->is($this->context->user)) {
            $query->withGlobalScope(
                VisibleTicketScope::class,
                new VisibleTicketScope($this->context),
            );
        }

        return $this->context->visibility()->constrainTickets($query);
    }
}
