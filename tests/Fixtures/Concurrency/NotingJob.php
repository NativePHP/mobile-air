<?php

namespace Tests\Fixtures\Concurrency;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A job that notes its value as it runs. */
class NotingJob implements ShouldQueue
{
    use Queueable;

    /** @var list<string> */
    public static array $noted = [];

    public function __construct(public string $value) {}

    public function handle(): void
    {
        static::$noted[] = $this->value;
    }
}
