<?php

namespace Omidsandi\Media;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MediaFolder extends Model
{
    protected $fillable = ['parent_id', 'name', 'slug', 'path', 'sort'];

    /** Disk path relative to public disk, e.g. uploads/photos */
    public function diskPath(): string
    {
        if (! filled($this->path)) {
            return 'uploads';
        }

        return 'uploads/'.trim(str_replace('\\', '/', (string) $this->path), '/');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort')->orderBy('name');
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'folder_id');
    }
}
