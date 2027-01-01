<?php

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

class AuthenticatePanelUser extends Authenticate
{
    /**
     * Send a signed-in user who opens another panel's page to their own panel.
     *
     * @param  Request  $request
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();

        if (
            $user instanceof FilamentUser
            && $this->isPageVisit($request)
            && ! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())
        ) {
            $this->redirectToAccessiblePanel($user);
        }

        parent::authenticate($request, $guards);
    }

    /**
     * Livewire, JSON, and form requests keep the normal 403 response.
     */
    private function isPageVisit(Request $request): bool
    {
        return $request->isMethodSafe()
            && ! $request->expectsJson()
            && ! $request->hasHeader('X-Livewire');
    }

    private function redirectToAccessiblePanel(FilamentUser $user): void
    {
        foreach (Filament::getPanels() as $panel) {
            if ($user->canAccessPanel($panel)) {
                throw new HttpResponseException(redirect()->to($panel->getUrl()));
            }
        }
    }
}
