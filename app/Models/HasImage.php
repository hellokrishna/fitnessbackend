<?php

namespace App\Models;

/**
 * A catalog picture. `seed:` paths are the files shipped with the seeder; anything else is an upload.
 */
trait HasImage
{
    public function initializeHasImage(): void
    {
        $this->append('image_url');
        $this->makeHidden('image_path');
    }

    public function getImageUrlAttribute(): ?string
    {
        $path = $this->attributes['image_path'] ?? null;

        return $path ? "/api/v1/public/catalog/{$this->getTable()}/{$this->getKey()}?v=".substr(md5($path), 0, 8) : null;
    }
}
