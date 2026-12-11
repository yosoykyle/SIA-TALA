<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Auth\AccountSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LegacyAccountSecurityRedirectController extends Controller
{
    public function __invoke(Request $request, string $panelId): RedirectResponse
    {
        abort_unless(in_array($panelId, ['admin', 'student', 'applicant'], true), 404);

        $query = $request->getQueryString();

        return redirect(AccountSecurity::getUrl(panel: $panelId).($query !== null && $query !== '' ? '?'.$query : ''));
    }
}
