<?php

namespace Database\Factories;

use App\Enums\CommentVisibility;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class TicketCommentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'author_user_id' => User::factory(),
            'visibility' => CommentVisibility::CustomerVisible,
            'body' => fake()->paragraph(),
        ];
    }

    public function internalNote(): static
    {
        return $this->state(fn (): array => [
            'visibility' => CommentVisibility::InternalNote,
        ]);
    }
}
