<?php

namespace App\Models;

use Database\Factories\CampusPhotoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * @property int $id
 * @property string $path
 * @property string $description
 * @property int $sort_order
 * @property bool $is_visible
 * @property Carbon|null $updated_at
 */
class CampusPhoto extends Model
{
    /** @use HasFactory<CampusPhotoFactory> */
    use HasFactory, LogsActivity;

    public const Directory = 'campus-photos/';

    public const MaximumPhotos = 10;

    protected $fillable = ['path', 'description', 'sort_order', 'is_visible', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_visible' => 'boolean'];
    }

    /**
     * @param  Builder<CampusPhoto>  $query
     * @return Builder<CampusPhoto>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /** The stored name is random per upload, so a replaced photo always gets a new address. */
    public function url(): string
    {
        return route('campus-photos.show', ['campusPhoto' => $this, 'v' => pathinfo($this->path, PATHINFO_FILENAME)]);
    }

    public function hasManagedPath(): bool
    {
        return preg_match('#^campus-photos/[A-Za-z0-9]{40}\.webp$#', $this->path) === 1;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('public_content')->logOnly(['description', 'sort_order', 'is_visible', 'path'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
