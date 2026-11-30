<?php

namespace App\Http\Controllers;

use App\Http\Responses\InactivityLogoutResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SessionActivityController extends Controller
{
    /**
     * Confirm that the signed-in person is still present.
     *
     * The canonical session policy middleware on this route records the renewed
     * activity; it also ends a session that has already passed its idle limit.
     */
    public function continue(): Response
    {
        return response()->noContent();
    }

    /**
     * End the session after the on-screen inactivity countdown reaches zero and
     * return the person to the shared sign-in page.
     */
    public function expire(Request $request, InactivityLogoutResponse $inactivityLogout): RedirectResponse
    {
        return $inactivityLogout->send($request);
    }
}
