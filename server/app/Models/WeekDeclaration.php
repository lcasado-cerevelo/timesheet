<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** «Esta semana no trabajé»: solo para consultores. Reemplaza el reclamo de la web por esa semana; no es una hoja. */
class WeekDeclaration extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['week_ending' => 'date:Y-m-d'];
    }
}
