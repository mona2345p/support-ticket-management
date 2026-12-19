<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintainCustomer
{
    use TransactionalAction;

    /**
     * @var array<int, string>
     */
    private const ALLOWED_FIELDS = [
        'name',
        'contact_identity',
        'contact_details',
        'status',
    ];

    public function execute(Customer $customer, array $attributes, User $actor): Customer
    {
        $context = new AccessContext($actor);

        if (! $context->isAdmin() || ! $context->isActive()) {
            throw new AuthorizationException('Only active Admin users can maintain customer records.');
        }

        $this->rejectUnknownFields($attributes);

        $validated = Validator::make($attributes, [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'contact_identity' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('customers', 'contact_identity')->ignore($customer->getKey()),
            ],
            'contact_details' => ['sometimes', 'required', 'array', 'min:1'],
            'status' => ['sometimes', 'required', 'string', Rule::in([
                CustomerAccountStatus::Pending->value,
                CustomerAccountStatus::Active->value,
            ])],
        ])->validate();

        return $this->executeTransaction(function () use ($customer, $validated, $actor): Customer {
            $customerData = array_intersect_key($validated, array_flip([
                'name',
                'contact_identity',
                'contact_details',
            ]));

            if ($customerData !== []) {
                $customer->fill($customerData);
                $customer->save();
            }

            if (array_key_exists('status', $validated)) {
                $account = $customer->customerAccount()->firstOrFail();
                $status = CustomerAccountStatus::from($validated['status']);
                $account->status = $status;

                if ($status === CustomerAccountStatus::Active) {
                    $account->approved_by_user_id ??= $actor->getKey();
                    $account->approved_at ??= now();
                } else {
                    $account->approved_by_user_id = null;
                    $account->approved_at = null;
                }

                $account->save();
            }

            return $customer->refresh();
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
            $messages[(string) $field] = 'This field is not allowed during customer maintenance.';
        }

        throw ValidationException::withMessages($messages);
    }
}
