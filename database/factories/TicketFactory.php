<?php

namespace Database\Factories;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ticket>
 */
class TicketFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(6),
            'description' => fake()->paragraph(),
            'customer_id' => Customer::factory(),
            'department_id' => Department::factory(),
            'status' => TicketStatus::New,
            'priority' => TicketPriority::Medium,
            'assignee_user_id' => null,
            'due_date' => now()->addDays(fake()->numberBetween(1, 30))->toDateString(),
            'created_by_user_id' => User::factory(),
            'version' => 0,
        ];
    }

    public function createdBy(User $user): static
    {
        return $this->state(fn (): array => [
            'created_by_user_id' => $user->getKey(),
        ]);
    }

    public function forCustomer(Customer $customer): static
    {
        return $this->state(fn (): array => [
            'customer_id' => $customer->getKey(),
        ]);
    }

    public function forDepartment(Department $department): static
    {
        return $this->state(fn (): array => [
            'department_id' => $department->getKey(),
        ]);
    }

    public function assignedTo(User $user): static
    {
        return $this->state(fn (): array => [
            'assignee_user_id' => $user->getKey(),
        ]);
    }

    public function unassigned(): static
    {
        return $this->state(fn (): array => [
            'assignee_user_id' => null,
        ]);
    }

    public function withStatus(TicketStatus $status): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
        ]);
    }

    public function withPriority(TicketPriority $priority): static
    {
        return $this->state(fn (): array => [
            'priority' => $priority,
        ]);
    }

    public function overdue(): static
    {
        return $this->state(fn (): array => [
            'due_date' => now()->subDay()->toDateString(),
            'status' => TicketStatus::InProgress,
        ]);
    }
}
