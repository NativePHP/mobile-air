<?php

namespace Native\Mobile\Edge;

use Closure;
use Illuminate\Contracts\View\Engine;
use Illuminate\View\Engines\CompilerEngine;
use Throwable;

/**
 * Gives the partials and Blade components in a native view the `$this`
 * of that view: the native component that a press in them calls. So
 * they can use its private methods, just as the view itself can.
 *
 * Laravel has one place for a Blade engine, and Livewire uses it too.
 * This one sits in it while the outermost native view renders, and
 * gives it back when the view is done or a partial in it fails.
 *
 * Each of those renders makes a new engine. An engine remembers which
 * views it found up to date, so one that lived on would not notice
 * that a partial was edited, and would go on with the old text.
 */
class NativeViewEngine extends CompilerEngine
{
    private function __construct(private readonly Engine $previous)
    {
        parent::__construct(app('blade.compiler'));
    }

    /** Take the place of Blade's engine, until giveBack() is called. */
    public static function takeOver(): self
    {
        $engines = app('view.engine.resolver');
        $engine = new self($engines->resolve('blade'));

        $engines->register('blade', fn () => $engine);

        return $engine;
    }

    public function giveBack(): void
    {
        app('view.engine.resolver')->register('blade', fn () => $this->previous);
    }

    public function get($path, array $data = []): string
    {
        // A Livewire component can be rendered in a native view, as HTML
        // for a web view. Its views have a `__livewire` variable, and
        // Livewire's engine binds their `$this` to that component.
        if (isset($data['__livewire'])) {
            return $this->previous->get($path, $data);
        }

        return parent::get($path, $data);
    }

    /**
     * The view sees both parameters, and a variable it is passed loses to
     * one with the same name. The underscores keep them apart, the way
     * Filesystem::getRequire() in Laravel and Livewire's engine do.
     */
    protected function evaluatePath($__path, $__data): string
    {
        $component = NativeElementCollector::owner();
        $level = ob_get_level();

        ob_start();

        try {
            Closure::bind(function () use ($__path, $__data) {
                extract($__data, EXTR_SKIP);

                include $__path;
            }, $component, $component)();
        } catch (Throwable $e) {
            $this->handleViewException($e, $level);
        }

        return ltrim(ob_get_clean());
    }
}
