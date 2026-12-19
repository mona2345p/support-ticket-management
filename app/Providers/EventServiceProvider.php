<?php

namespace App\Providers;

use App\Events\CustomerVisibleReplyAdded;
use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Events\TicketStatusChanged;
use App\Listeners\NotifySupervisorTicketEvent;
use App\Listeners\NotifyTicketEventRecipients;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected static $shouldDiscoverEvents = false;

    public function register(): void
    {
        parent::register();

        ServiceProvider::disableEventDiscovery();
    }

    /**
     * @var array<string, array<int, class-string>>
     */
    protected $listen = [
        TicketCreated::class => [
            NotifySupervisorTicketEvent::class,
        ],
        TicketAssigned::class => [
            NotifyTicketEventRecipients::class,
            NotifySupervisorTicketEvent::class,
        ],
        TicketStatusChanged::class => [
            NotifyTicketEventRecipients::class,
            NotifySupervisorTicketEvent::class,
        ],
        CustomerVisibleReplyAdded::class => [
            NotifyTicketEventRecipients::class,
        ],
    ];
}
