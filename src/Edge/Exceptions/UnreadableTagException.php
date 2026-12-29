<?php

namespace Native\Mobile\Edge\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * An element tag whose attributes the precompiler can't make out. It leaves
 * such a tag as plain markup, which a native render throws away without a
 * trace.
 */
class UnreadableTagException extends RuntimeException
{
    /** @param  string  $source  the template from the tag on */
    public static function forTag(string $source, ?string $viewPath = null): self
    {
        $where = $viewPath !== null ? ' in '.str_replace(rtrim(base_path(), '/').'/', '', $viewPath) : '';
        $start = Str::limit(Str::squish(Str::substr($source, 0, 500)), 120, '…');

        return new self(
            "Can't read this tag{$where}, so it would not be rendered:\n{$start}\n"
            .'Look for a quote inside an attribute wrapped in the same quotes (write :src="asset(\'a.png\')", not '
            .':src="asset("a.png")"), a quote that is never closed, or a / outside quotes.'
        );
    }
}
