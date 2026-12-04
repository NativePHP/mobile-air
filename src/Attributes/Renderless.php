<?php

namespace Native\Mobile\Attributes;

use Attribute;

/**
 * Keeps the frame on screen after the method runs, so the screen does not
 * render again for it. For a method that changes nothing a view reads,
 * say a poll that only starts an async task whose callback renders.
 *
 *     #[Poll(2000)]
 *     #[Renderless]
 *     public function refresh(): void
 *     {
 *         AsyncTask::dispatch(static fn () => Readings::take())
 *             ->finished(fn (array $reading) => $this->reading = $reading);
 *     }
 *
 * It works on an action, a #[Poll] method, an #[On] handler and the method
 * that a parent's tag binding calls. Whatever else asks for a frame, in
 * the same turn, such as another handler or a timer, still gets one.
 *
 * A method that decides as it runs calls `$this->skipRender()` instead.
 * Under Jump, the screen renders anyway, as PHP cannot see the phone
 * drop its tree there, so a frame is kept in a device build only.
 *
 * With app.debug on, a method that keeps rendering the frame on screen
 * is named once in Laravel's log at info, after 30 such renders, so
 * that a developer need not spot a missing attribute themselves.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class Renderless {}
