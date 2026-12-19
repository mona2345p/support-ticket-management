<?php

namespace App\Filament\Concerns;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

trait HasTicketActivitiesRelationManager
{
    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->scopedActivitiesQuery($query))
            ->defaultSort('created_at')
            ->defaultSort('id')
            ->columns([
                TextColumn::make('event')
                    ->label('Event')
                    ->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->headline()->toString())
                    ->badge(),
                TextColumn::make('actor.name')
                    ->label('Actor')
                    ->placeholder('System'),
                TextColumn::make('before')
                    ->label('Before')
                    ->formatStateUsing(fn (mixed $state): string => $this->formatActivityValue($state))
                    ->wrap(),
                TextColumn::make('after')
                    ->label('After')
                    ->formatStateUsing(fn (mixed $state): string => $this->formatActivityValue($state))
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([])
            ->toolbarActions([])
            ->headerActions([])
            ->paginated(false);
    }

    protected function scopedActivitiesQuery(Builder $query): Builder
    {
        return $this->baseActivitiesQuery($query);
    }

    protected function baseActivitiesQuery(Builder $query): Builder
    {
        return $query
            ->with('actor')
            ->where('ticket_id', $this->getOwnerRecord()->getKey())
            ->orderBy('created_at')
            ->orderBy('id');
    }

    protected function formatActivityValue(mixed $value): string
    {
        if ($value === null || $value === []) {
            return '—';
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $value = $decoded;
            } else {
                return $value;
            }
        }

        if (! is_array($value)) {
            return (string) $value;
        }

        return collect($value)
            ->map(function (mixed $item, string $key): string {
                $label = str($key)->replace('_', ' ')->headline()->toString();
                $display = match (true) {
                    is_array($item) => json_encode($item, JSON_UNESCAPED_SLASHES),
                    is_bool($item) => $item ? 'Yes' : 'No',
                    $item === null, $item === '' => '—',
                    default => (string) $item,
                };

                return "{$label}: {$display}";
            })
            ->implode('; ');
    }
}
