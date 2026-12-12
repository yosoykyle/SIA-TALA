<?php

namespace App\Http\Controllers;

use App\Filament\Student\Pages\Academics;
use Illuminate\Http\RedirectResponse;

class StudentGradesViewRedirectController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        abort_unless(Academics::canAccess(), 403);

        return redirect(Academics::getUrl(['view' => 'record'], panel: 'student'));
    }
}
