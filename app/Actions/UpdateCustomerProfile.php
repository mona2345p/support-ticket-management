<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Models\Customer;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class UpdateCustomerProfile
{
    use TransactionalAction;

    /**
     * @var array<int, string>
     */
    private const ALLOWED_TOP_LEVEL_FIELDS = ['user', 'customer'];

    /**
     * @var array<int, string>
     */
    private const ALLOWED_USER_FIELDS = ['name', 'email'];

    /**
     * @var array<int, string>
     */
    private const ALLOWED_CUSTOMER_FIELDS = ['name', 'contact_identity', 'contact_details'];

    /**
     * @return array{user: User, customer: Customer}
     */
    public function execute(array $attributes, User $actor): array
    {
        $this->authorize($actor);
        $this->rejectUnknownFields($attributes);

        $account = $actor->customerAccount()->first();

        if ($account === null) {
            throw new AuthorizationException('Only active customer accounts can update their profile.');
        }

        $customerId = (int) $account->customer_id;

        $validated = Validator::make($attributes, [
            'user' => ['required', 'array'],
            'user.name' => ['required', 'string', 'max:255'],
            'user.email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($actor->getKey()),
            ],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer.contact_identity' => [
                'required',
                'string',
                'max:255',
                Rule::unique('customers', 'contact_identity')->ignore($customerId),
            ],
            'customer.contact_details' => ['required', 'array', 'min:1'],
        ])->validate();

        return $this->executeTransaction(function () use ($actor, $validated, $customerId): array {
            $lockedUser = User::query()
                ->whereKey($actor->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize($lockedUser);

            $lockedAccount = $lockedUser->customerAccount()
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedAccount->customer_id !== $customerId) {
                throw new AuthorizationException('Only active customer accounts can update their profile.');
            }

            $lockedCustomer = Customer::withoutGlobalScopes()
                ->whereKey($lockedAccount->customer_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedUser->fill([
                'name' => $validated['user']['name'],
                'email' => $validated['user']['email'],
            ]);
            $lockedUser->save();

            $lockedCustomer->fill([
                'name' => $validated['customer']['name'],
                'contact_identity' => $validated['customer']['contact_identity'],
                'contact_details' => $validated['customer']['contact_details'],
            ]);
            $lockedCustomer->save();

            return [
                'user' => $lockedUser->refresh(),
                'customer' => $lockedCustomer->refresh(),
            ];
        });
    }

    private function authorize(User $user): void
    {
        $context = new AccessContext($user);

        if (! $context->isCustomer() || ! $context->isActive() || ! $context->isCustomerAccountActive()) {
            throw new AuthorizationException('Only active customer accounts can update their profile.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rejectUnknownFields(array $attributes): void
    {
        $messages = [];

        foreach (array_diff(array_keys($attributes), self::ALLOWED_TOP_LEVEL_FIELDS) as $field) {
            $messages[(string) $field] = 'This field is not allowed during profile update.';
        }

        $this->rejectUnknownNestedFields($attributes, 'user', self::ALLOWED_USER_FIELDS, $messages);
        $this->rejectUnknownNestedFields($attributes, 'customer', self::ALLOWED_CUSTOMER_FIELDS, $messages);

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, string>  $allowed
     * @param  array<string, string>  $messages
     */
    private function rejectUnknownNestedFields(array $attributes, string $key, array $allowed, array &$messages): void
    {
        $value = $attributes[$key] ?? null;

        if (! is_array($value)) {
            return;
        }

        foreach (array_diff(array_keys($value), $allowed) as $field) {
            $messages["{$key}.{$field}"] = 'This field is not allowed during profile update.';
        }
    }
}
