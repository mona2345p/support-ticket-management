<?php

namespace App\Filament\Customer\Pages;

use App\Actions\UpdateCustomerProfile;
use App\Models\Customer;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Enums\Alignment;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class Profile extends Page
{
    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    protected static ?string $navigationLabel = 'Profile';

    protected static ?string $title = 'Profile';

    protected static ?string $slug = 'profile';

    protected string $view = 'filament-panels::pages.page';

    public function mount(): void
    {
        $this->fillForm();
    }

    #[Exposed]
    public function save(): void
    {
        $user = $this->getUser();

        $data = $this->form->getState();

        app(UpdateCustomerProfile::class)->execute([
            'user' => [
                'name' => $data['user']['name'] ?? null,
                'email' => $data['user']['email'] ?? null,
            ],
            'customer' => [
                'name' => $data['customer']['name'] ?? null,
                'contact_identity' => $data['customer']['contact_identity'] ?? null,
                'contact_details' => $data['customer']['contact_details'] ?? null,
            ],
        ], $user);

        $this->fillForm();

        Notification::make()
            ->title('Profile updated')
            ->success()
            ->send();
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->operation('edit')
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account')
                    ->schema([
                        TextInput::make('user.name')
                            ->label('Name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('user.email')
                            ->label('Email address')
                            ->email()
                            ->required()
                            ->maxLength(255),
                    ]),
                Section::make('Customer')
                    ->schema([
                        TextInput::make('customer.name')
                            ->label('Customer name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('customer.contact_identity')
                            ->label('Contact identity')
                            ->required()
                            ->maxLength(255),
                        KeyValue::make('customer.contact_details')
                            ->label('Contact details')
                            ->required(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make($this->getFormActions())
                            ->alignment(Alignment::Start)
                            ->key('form-actions'),
                    ]),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Save')
                ->submit('save')
                ->keyBindings(['mod+s']),
        ];
    }

    protected function fillForm(): void
    {
        $user = $this->getUser();
        $customer = $this->getCustomer($user);

        $this->form->fill([
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
            ],
            'customer' => [
                'name' => $customer->name,
                'contact_identity' => $customer->contact_identity,
                'contact_details' => $customer->contact_details ?? [],
            ],
        ]);
    }

    protected function getUser(): Authenticatable&Model
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new LogicException('The authenticated user object must be an Eloquent model.');
        }

        return $user;
    }

    protected function getCustomer(User $user): Customer
    {
        $customer = $user->customerAccount()->with('customer')->firstOrFail()->customer;

        if (! $customer instanceof Customer) {
            throw new LogicException('The authenticated customer profile is missing.');
        }

        return $customer;
    }
}
