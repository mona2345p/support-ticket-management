<?php

namespace App\Filament\Customer\Pages;

use App\Actions\RegisterCustomer;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\RegistrationResponse;
use Filament\Auth\Pages\Register as BaseRegister;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Password;

class CustomerRegister extends BaseRegister
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getContactIdentityFormComponent(),
                $this->getContactDetailsFormComponent(),
            ]);
    }

    public function register(): ?RegistrationResponse
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        if ($this->isRegisterRateLimited($this->data['email'] ?? '')) {
            return null;
        }

        $this->wrapInDatabaseTransaction(function (): void {
            $this->callHook('beforeValidate');

            $data = $this->form->getState();

            $this->callHook('afterValidate');

            $data = $this->mutateFormDataBeforeRegister($data);

            $this->callHook('beforeRegister');

            app(RegisterCustomer::class)->execute([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'contact_identity' => $data['contact_identity'],
                'contact_details' => $data['contact_details'],
            ]);

            $this->callHook('afterRegister');
        });

        Notification::make()
            ->title('Registration submitted')
            ->body('Your account is pending approval. You can sign in after an administrator activates it.')
            ->success()
            ->send();

        $this->redirect(filament()->getLoginUrl());

        return null;
    }

    protected function getPasswordFormComponent(): Component
    {
        return TextInput::make('password')
            ->label(__('filament-panels::auth/pages/register.form.password.label'))
            ->password()
            ->revealable(filament()->arePasswordsRevealable())
            ->required()
            ->rule(Password::default())
            ->showAllValidationMessages()
            ->same('passwordConfirmation')
            ->validationAttribute(__('filament-panels::auth/pages/register.form.password.validation_attribute'));
    }

    protected function getContactIdentityFormComponent(): TextInput
    {
        return TextInput::make('contact_identity')
            ->label('Contact identity')
            ->required()
            ->maxLength(255)
            ->unique('customers', 'contact_identity');
    }

    protected function getContactDetailsFormComponent(): KeyValue
    {
        return KeyValue::make('contact_details')
            ->label('Contact details')
            ->required();
    }
}
