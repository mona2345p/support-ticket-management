<?php

use App\Providers\AppServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\AgentPanelProvider;
use App\Providers\Filament\CustomerPanelProvider;
use App\Providers\Filament\SupervisorPanelProvider;

return [
    AppServiceProvider::class,
    EventServiceProvider::class,
    AdminPanelProvider::class,
    AgentPanelProvider::class,
    CustomerPanelProvider::class,
    SupervisorPanelProvider::class,
];
