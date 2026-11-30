<?php

namespace App\Http\Controllers;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WorkspaceContextController extends Controller
{
    public function store(Request $request, WorkspaceContextResolver $resolver): RedirectResponse
    {
        $validated = $request->validate(['context' => ['required', 'string']]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return redirect()->to($resolver->select($user, $validated['context']));
    }
}
