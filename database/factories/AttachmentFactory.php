<?php

namespace Database\Factories;

use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class AttachmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'ticket_comment_id' => null,
            'uploader_user_id' => User::factory(),
            'storage_key' => 'attachments/'.Str::uuid()->toString().'.pdf',
            'original_name' => fake()->word().'.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => fake()->numberBetween(1, 10 * 1024 * 1024),
            'uploaded_at' => now(),
        ];
    }

    public function forComment(TicketComment $comment): static
    {
        return $this->state(fn (): array => [
            'ticket_id' => $comment->ticket_id,
            'ticket_comment_id' => $comment->getKey(),
        ]);
    }

    public function image(): static
    {
        return $this->state(fn (): array => [
            'original_name' => fake()->word().'.png',
            'mime_type' => 'image/png',
        ]);
    }
}
