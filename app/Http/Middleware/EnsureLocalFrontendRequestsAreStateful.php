<?php

namespace App\Http\Middleware;

use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful as SanctumEnsureFrontendRequestsAreStateful;

class EnsureLocalFrontendRequestsAreStateful extends SanctumEnsureFrontendRequestsAreStateful
{
    protected function configureSecureCookieSessions()
    {
        parent::configureSecureCookieSessions();

        if (SetLocalFrontendSessionCookiePolicy::isLocalFrontendRequest(request())) {
            config(['session.same_site' => 'none']);
        }
    }
}
