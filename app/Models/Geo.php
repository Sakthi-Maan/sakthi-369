<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Geo extends Model
{
    //
      protected $table = 'geo';

    // Mass assignable columns
    protected $fillable = [
        'city',
        'state',
    ];
}
