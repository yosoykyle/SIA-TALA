<?php

namespace App\Http\Responses;

use Laravel\Fortify\Http\Responses\LogoutResponse;
use Symfony\Component\HttpFoundation\Response;

class AuthScreenLogoutResponse extends LogoutResponse
{
    public function toResponse($request): Response
    {
        if (! $request->wantsJson() && $request->routeIs('auth.sign-out')) {
            return redirect()->route('public.sign-in');
        }

        return parent::toResponse($request);
    }
}
