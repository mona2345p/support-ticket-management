<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class CustomerFactory extends Factory
{
    public function definition(): array
    {
        $email = fake()->unique()->safeEmail();

        return [
            'name' => fake()->name(),
            'contact_identity' => $email,
            'contact_details' => [
                'email' => $email,
                'phone' => fake()->phoneNumber(),
            ],
        ];
    }
}
