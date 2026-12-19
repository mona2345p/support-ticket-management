<?php

namespace App\Filament\Supervisor\Pages;

use App\Exports\VisibleReportExport;
use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\Metrics\TicketMetrics;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

class Reports extends Page
{
    protected static ?string $navigationLabel = 'Reports';

    protected static ?string $title = 'Reports';

    protected static ?string $slug = 'reports';

    protected string $view = 'filament-panels::pages.page';

    public static function canAccess(): bool
    {
        $context = AccessContext::current();

        return $context->isSupervisor() && $context->isActive();
    }

    /**
     * @return array<int, Action>
     */
    public function getHeaderActions(): array
    {
        return [
            $this->exportAction('csv'),
            $this->exportAction('xlsx'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $data = $this->reportData();

        return $schema
            ->components([
                Section::make('Summary')
                    ->schema([
                        Text::make('Total Tickets: '.$data['summary']['total']),
                        Text::make('Open Tickets: '.$data['summary']['open']),
                        Text::make('Overdue Tickets: '.$data['summary']['overdue']),
                        Text::make('Unassigned Tickets: '.$data['summary']['unassigned']),
                    ]),
                Section::make('Status')
                    ->schema($this->countLines($data['status'])),
                Section::make('Priority')
                    ->schema($this->countLines($data['priority'])),
                Section::make('Departments')
                    ->schema($this->countLines($data['departments'])),
                Section::make('Staff Workload')
                    ->schema($this->workloadLines($data['workload'])),
                Section::make('Staff Performance')
                    ->schema($this->performanceLines($data['performance'])),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reportData(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [
                'summary' => [
                    'total' => 0,
                    'open' => 0,
                    'overdue' => 0,
                    'unassigned' => 0,
                ],
                'status' => [],
                'priority' => [],
                'departments' => [],
                'workload' => [],
                'performance' => [],
            ];
        }

        $metrics = TicketMetrics::for($user);

        return [
            'summary' => $metrics->summary(),
            'status' => $metrics->statusCounts(),
            'priority' => $metrics->priorityCounts(),
            'departments' => $metrics->departmentCounts(),
            'workload' => $metrics->workload(),
            'performance' => $metrics->performance(),
        ];
    }

    private function exportAction(string $format): Action
    {
        $label = strtoupper($format);

        return Action::make("exportReports{$label}")
            ->label("Export {$label}")
            ->action(function () use ($format) {
                $path = app(VisibleReportExport::class)->generate($format);

                return redirect()->route('exports.download', ['export' => $path]);
            });
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<int, Text>
     */
    private function countLines(array $counts): array
    {
        $lines = [];

        foreach ($counts as $label => $count) {
            $lines[] = Text::make($label.': '.$count);
        }

        return $lines === [] ? [Text::make('No authorized records.')] : $lines;
    }

    /**
     * @param  array<int, array{name: string, open: int}>  $workload
     * @return array<int, Text>
     */
    private function workloadLines(array $workload): array
    {
        $lines = [];

        foreach ($workload as $row) {
            $lines[] = Text::make($row['name'].': '.$row['open'].' open tickets');
        }

        return $lines === [] ? [Text::make('No authorized records.')] : $lines;
    }

    /**
     * @param  array<int, array{name: string, resolved: int, closed: int}>  $performance
     * @return array<int, Text>
     */
    private function performanceLines(array $performance): array
    {
        $lines = [];

        foreach ($performance as $row) {
            $lines[] = Text::make(
                $row['name'].': '.$row['resolved'].' resolved, '.$row['closed'].' closed'
            );
        }

        return $lines === [] ? [Text::make('No authorized records.')] : $lines;
    }
}
