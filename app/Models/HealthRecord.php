<?php

namespace App\Models;

class HealthRecord extends Base
{
    protected $casts = ['title' => 'encrypted', 'details' => 'encrypted', 'file_name' => 'encrypted', 'recorded_on' => 'date:Y-m-d'];
    protected $hidden = ['file_path'];
    protected $appends = ['has_file'];

    public function getHasFileAttribute(): bool { return (bool) $this->file_path; }
}
