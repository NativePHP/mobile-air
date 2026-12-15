<?php

namespace Tests\Fixtures\Concurrency;

/** An exception that declares no constructor. The one it inherits takes arguments. */
class RateLimitedForNow extends RateLimited {}
