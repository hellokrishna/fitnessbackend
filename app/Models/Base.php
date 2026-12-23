<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Attributes are only ever filled from validated input, never raw request data. */
abstract class Base extends Model
{
    use HasUlids;

    protected $guarded = [];
}
