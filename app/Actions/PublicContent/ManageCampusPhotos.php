<?php

namespace App\Actions\PublicContent;

use App\Models\CampusPhoto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ManageCampusPhotos
{
    public const MaximumKilobytes = 8192;

    private const MinimumWidth = 800;

    private const MinimumHeight = 500;

    private const MaximumPixels = 16_000_000;

    private const OutputWidth = 1920;

    /** @param array{description?: mixed, is_visible?: mixed} $data */
    public function create(User $actor, mixed $image, array $data): CampusPhoto
    {
        Gate::forUser($actor)->authorize('create', CampusPhoto::class);
        $values = $this->validate($data);
        $path = $this->store($image);

        try {
            return DB::transaction(function () use ($actor, $values, $path): CampusPhoto {
                $photos = CampusPhoto::query()->lockForUpdate()->get(['id', 'sort_order']);

                if ($photos->count() >= CampusPhoto::MaximumPhotos) {
                    throw ValidationException::withMessages(['image' => 'The gallery holds up to '.CampusPhoto::MaximumPhotos.' photos. Delete one before adding another.']);
                }

                return CampusPhoto::query()->create([
                    ...$values,
                    'path' => $path,
                    'sort_order' => ((int) $photos->max('sort_order')) + 1,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }
    }

    /** @param array{description?: mixed, is_visible?: mixed} $data */
    public function update(CampusPhoto $photo, User $actor, array $data, mixed $image = null): CampusPhoto
    {
        Gate::forUser($actor)->authorize('update', $photo);
        $values = $this->validate($data);
        $path = $image !== null ? $this->store($image) : null;

        try {
            [$saved, $replaced] = DB::transaction(function () use ($photo, $actor, $values, $path): array {
                $current = CampusPhoto::query()->lockForUpdate()->findOrFail($photo->id);
                $previous = clone $current;
                $current->update([...$values, ...($path !== null ? ['path' => $path] : []), 'updated_by' => $actor->id]);

                return [$current, $path !== null ? $previous : null];
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }

            throw $exception;
        }

        $this->deleteFile($replaced);

        return $saved;
    }

    public function setVisibility(CampusPhoto $photo, User $actor, bool $visible): void
    {
        Gate::forUser($actor)->authorize('update', $photo);
        $photo->update(['is_visible' => $visible, 'updated_by' => $actor->id]);
    }

    public function delete(CampusPhoto $photo, User $actor): void
    {
        Gate::forUser($actor)->authorize('delete', $photo);
        $photo->delete();
        $this->deleteFile($photo);
    }

    /** @param array<int|string> $orderedIds */
    public function reorder(array $orderedIds, User $actor): void
    {
        Gate::forUser($actor)->authorize('reorder', CampusPhoto::class);

        DB::transaction(function () use ($orderedIds, $actor): void {
            $photos = CampusPhoto::query()->ordered()->lockForUpdate()->get()->keyBy('id');
            $listed = collect($orderedIds)->map(fn (mixed $id): int => (int) $id)->unique()->filter(fn (int $id): bool => $photos->has($id));
            $order = $listed->merge($photos->keys()->diff($listed))->values();

            foreach ($order as $index => $id) {
                $photos[$id]->update(['sort_order' => $index + 1, 'updated_by' => $actor->id]);
            }
        });
    }

    public function move(CampusPhoto $photo, User $actor, int $step): void
    {
        $order = CampusPhoto::query()->ordered()->pluck('id')->all();
        $from = array_search($photo->id, $order, true);
        $to = $from === false ? null : $from + $step;

        if ($to === null || ! array_key_exists($to, $order)) {
            return;
        }

        [$order[$from], $order[$to]] = [$order[$to], $order[$from]];
        $this->reorder($order, $actor);
    }

    /**
     * @param  array{description?: mixed, is_visible?: mixed}  $data
     * @return array{description: string, is_visible: bool}
     */
    private function validate(array $data): array
    {
        $values = Validator::make($data, [
            'description' => ['required', 'string', 'max:160'],
            'is_visible' => ['sometimes', 'boolean'],
        ])->validate();

        return ['description' => trim($values['description']), 'is_visible' => (bool) ($values['is_visible'] ?? true)];
    }

    /** Re-encodes the upload, so embedded metadata such as GPS location never reaches the public file. */
    private function store(mixed $image): string
    {
        Validator::make(['image' => $image], [
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.self::MaximumKilobytes],
        ])->validate();

        if (! $image instanceof UploadedFile) {
            throw ValidationException::withMessages(['image' => 'Choose a valid image file.']);
        }

        $contents = (string) $image->get();
        $size = @getimagesizefromstring($contents);

        if ($size === false) {
            throw ValidationException::withMessages(['image' => 'This file could not be read as an image.']);
        }

        [$width, $height] = $size;

        if ($width < self::MinimumWidth || $height < self::MinimumHeight) {
            throw ValidationException::withMessages(['image' => 'Use a photo at least '.self::MinimumWidth.' × '.self::MinimumHeight.' pixels.']);
        }

        if ($width * $height > self::MaximumPixels) {
            throw ValidationException::withMessages(['image' => 'This photo is too large. Use one up to 16 megapixels.']);
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw ValidationException::withMessages(['image' => 'This file could not be read as an image.']);
        }

        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        if ($width > self::OutputWidth) {
            $source = imagescale($source, self::OutputWidth) ?: $source;
        }

        ob_start();
        $encoded = imagewebp($source, null, 82);
        $webp = (string) ob_get_clean();
        $path = CampusPhoto::Directory.Str::random(40).'.webp';

        if (! $encoded || $webp === '' || ! Storage::disk('local')->put($path, $webp)) {
            throw ValidationException::withMessages(['image' => 'Unable to save the photo. Try again.']);
        }

        return $path;
    }

    private function deleteFile(?CampusPhoto $photo): void
    {
        if ($photo?->hasManagedPath()) {
            Storage::disk('local')->delete($photo->path);
        }
    }
}
