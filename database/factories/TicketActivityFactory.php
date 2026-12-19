<?php

namespace Database\Factories;

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class TicketActivityFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'actor_user_id' => User::factory(),
            'event' => 'Ticket created',
            'before' => null,
            'after' => null,
            'created_at' => now(),
        ];
    }

    public function withEvent(string $event): static
    {
        return $this->state(fn (): array => [
            'event' => $event,
        ]);
    }

    public function withChanges(?array $before, ?array $after): static
    {
        return $this->state(fn (): array => [
            'before' => $before,
            'after' => $after,
        ]);
    }
}
