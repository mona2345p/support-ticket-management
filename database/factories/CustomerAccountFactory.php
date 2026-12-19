<?php

namespace Database\Factories;

use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class CustomerAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'customer_id' => Customer::factory(),
            'status' => CustomerAccountStatus::Pending,
            'approved_by_user_id' => null,
            'approved_at' => null,
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => CustomerAccountStatus::Pending,
            'approved_by_user_id' => null,
            'approved_at' => null,
        ]);
    }

    public function active(User $approver): static
    {
        return $this->state(fn (): array => [
            'status' => CustomerAccountStatus::Active,
            'approved_by_user_id' => $approver->getKey(),
            'approved_at' => now(),
        ]);
    }
}
