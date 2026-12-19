<?php

namespace App\Providers;

use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Scopes\VisibleAttachmentScope;
use App\Scopes\VisibleCustomerScope;
use App\Scopes\VisibleDepartmentScope;
use App\Scopes\VisibleTicketCommentScope;
use App\Scopes\VisibleTicketScope;
use App\Support\Access\AccessContext;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AccessContext::class, static fn (): AccessContext => AccessContext::current());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Department::addGlobalScope(new VisibleDepartmentScope);
        Ticket::addGlobalScope(new VisibleTicketScope);
        Customer::addGlobalScope(new VisibleCustomerScope);
        TicketComment::addGlobalScope(new VisibleTicketCommentScope);
        Attachment::addGlobalScope(new VisibleAttachmentScope);
    }
}
