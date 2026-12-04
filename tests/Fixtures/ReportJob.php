<?php

namespace Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A job that dispatches work of its own. The worker which runs it gives it its record. */
class ReportJob implements ShouldQueue
{
    use Queueable;

    public string $report = 'weekly';

    public function reads(): Closure
    {
        return fn () => $this->report;
    }
}
