<?php

namespace Tests\Fixtures;

use Closure;
use Illuminate\Database\Eloquent\Model;

/** A model that dispatches work of its own. */
class ReportRecord extends Model
{
    protected $guarded = [];

    public function readsItsName(): Closure
    {
        return fn () => $this->name;
    }
}
