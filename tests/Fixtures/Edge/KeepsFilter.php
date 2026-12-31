<?php

namespace Tests\Fixtures\Edge;

/** A trait of an app, with a property that the screens which use it declare with it. */
trait KeepsFilter
{
    private string $filter = 'all';

    public function filterBy(string $filter): static
    {
        $this->filter = $filter;

        return $this;
    }
}
