<?php

namespace App\Filament\Customer\Resources\TicketResource\RelationManagers;

use App\Filament\Concerns\HasTicketActivitiesRelationManager;
use App\Models\User;
use App\Support\Access\AccessContext;
use App\Support\Access\Visibility;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ActivitiesRelationManager extends RelationManager
{
    use HasTicketActivitiesRelationManager;

    protected static string $relationship = 'ticketActivities';

    protected static ?string $title = 'History';

    protected function scopedActivitiesQuery(Builder $query): Builder
    {
        return $this->visibility()
            ->constrainTicketActivities($this->baseActivitiesQuery($query));
    }

    protected function formatActivityValue(mixed $value): string
    {
        $payload = $this->normalizePayload($value);

        if (is_array($payload)) {
            $payload = $this->visibility()->sanitizeTicketActivityPayload($payload);
        }

        return $this->formatActivityValueFromArray($payload);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizePayload(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : null;
        }

        return null;
    }

    private function formatActivityValueFromArray(mixed $value): string
    {
        if ($value === null || $value === []) {
            return '—';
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

    private function visibility(): Visibility
    {
        $user = Auth::user();

        return (new AccessContext($user instanceof User ? $user : null))->visibility();
    }
}
