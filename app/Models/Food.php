<?php

namespace App\Models;

class Food extends Base
{
    use HasImage;

    protected $table = 'foods'; // Eloquent treats "food" as uncountable
}
