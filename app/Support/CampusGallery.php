<?php

namespace App\Support;

use App\Models\CampusPhoto;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;

/**
 * The one photo source for the landing page and every sign-in hero.
 */
final class CampusGallery
{
    /**
     * Photos managed in Public Content, or the tracked default photos when none can be shown.
     *
     * @return list<array{url: string, filename: string, description?: string}>
     */
    public static function slides(?string $preferredDefault = null): array
    {
        return self::managedSlides() ?: AuthBannerMedia::slides($preferredDefault);
    }

    /** @return list<array{url: string, filename: string, description: string}> */
    private static function managedSlides(): array
    {
        try {
            return CampusPhoto::query()->where('is_visible', true)->ordered()->limit(CampusPhoto::MaximumPhotos)->get()
                ->filter(fn (CampusPhoto $photo): bool => $photo->hasManagedPath() && Storage::disk('local')->exists($photo->path))
                ->map(fn (CampusPhoto $photo): array => [
                    'url' => $photo->url(),
                    'filename' => basename($photo->path),
                    'description' => $photo->description,
                ])
                ->values()
                ->all();
        } catch (QueryException $exception) {
            report($exception);

            return [];
        }
    }
}
