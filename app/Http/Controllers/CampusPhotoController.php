<?php

namespace App\Http\Controllers;

use App\Models\CampusPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class CampusPhotoController extends Controller
{
    /**
     * Visible photos are public; a hidden photo is only shown to staff who manage the gallery.
     */
    public function __invoke(Request $request, CampusPhoto $campusPhoto): Response
    {
        abort_unless($campusPhoto->is_visible || $request->user()?->can('view', $campusPhoto), 404);
        abort_unless($campusPhoto->hasManagedPath() && Storage::disk('local')->exists($campusPhoto->path), 404);

        return response(Storage::disk('local')->get($campusPhoto->path), 200, [
            'Content-Type' => 'image/webp',
            'Content-Disposition' => 'inline; filename="campus-photo.webp"',
            'Cache-Control' => $campusPhoto->is_visible ? 'private, max-age=3600' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
