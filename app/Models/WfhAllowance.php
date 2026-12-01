<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Work-from-home days allowed to one employee in one year (set by HR). */
class WfhAllowance extends Model
{
    protected $fillable = ['staff_id', 'year', 'days'];

    protected function casts(): array
    {
        return ['days' => 'decimal:1'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
