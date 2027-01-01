<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CreateCustomerAccount
{
    use TransactionalAction;

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'name',
        'email',
        'password',
        'contact_identity',
        'contact_details',
        'status',
    ];

    /**
     * @return array{customer: Customer, user: User, account: CustomerAccount}
     */
    public function execute(array $attributes, User $actor): array
    {
        $context = new AccessContext($actor);

        if (! $context->isAdmin() || ! $context->isActive()) {
            throw new AuthorizationException('Only active Admin users can provision customer accounts.');
        }

        $this->rejectUnknownFields($attributes);

        $validated = Validator::make($attributes, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'contact_identity' => [
                'required',
                'string',
                'max:255',
                'unique:customers,contact_identity',
            ],
            'contact_details' => ['required', 'array', 'min:1'],
            'status' => ['required', 'string', Rule::in([
                CustomerAccountStatus::Pending->value,
                CustomerAccountStatus::Active->value,
            ])],
        ])->validate();

        return $this->executeTransaction(function () use ($validated, $actor): array {
            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'active' => true,
            ]);

            $customer = Customer::query()->create([
                'name' => $validated['name'],
                'contact_identity' => $validated['contact_identity'],
                'contact_details' => $validated['contact_details'],
            ]);

            $status = CustomerAccountStatus::from($validated['status']);

            $account = new CustomerAccount([
                'user_id' => $user->getKey(),
                'customer_id' => $customer->getKey(),
            ]);
            $account->status = $status;
            $account->approved_by_user_id = $status === CustomerAccountStatus::Active
                ? $actor->getKey()
                : null;
            $account->approved_at = $status === CustomerAccountStatus::Active
                ? now()
                : null;
            $account->save();

            $user = app(AssignApplicationRole::class)
                ->execute($user, AccessContext::ROLE_CUSTOMER, $actor);

            return [
                'customer' => $customer,
                'user' => $user,
                'account' => $account,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rejectUnknownFields(array $attributes): void
    {
        $unknownFields = array_diff(array_keys($attributes), self::ALLOWED_FIELDS);

        if ($unknownFields === []) {
            return;
        }

        $messages = [];

        foreach ($unknownFields as $field) {
            $messages[(string) $field] = 'This field is not allowed during customer provisioning.';
        }

        throw ValidationException::withMessages($messages);
    }
}
