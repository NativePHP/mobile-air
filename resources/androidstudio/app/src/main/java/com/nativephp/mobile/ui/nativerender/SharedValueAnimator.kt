package com.nativephp.mobile.ui.nativerender

import android.animation.ValueAnimator
import android.view.Choreographer

/**
 * Plays the motions PHP starts on shared values (`SharedValue.Animate`), one
 * step per screen refresh. Main thread only.
 *
 * Anything else that writes a value through [SharedValueStore.set], such as a
 * finger on a gesture area, takes it over and ends its motion.
 *
 * iOS twin: `NativeRender/SharedValueAnimator.swift`.
 */
internal object SharedValueAnimator {
    /**
     * The most one frame moves a motion on. After a hang, or time in the
     * background, it carries on from where it was.
     */
    private const val LONGEST_FRAME = 0.25

    private val runs = mutableMapOf<Int, SharedValueRun>()
    private val counts = mutableMapOf<Int, Int>()
    private var lastFrame: Long? = null
    private var scheduled = false
    private val frame = Choreographer.FrameCallback { nanos -> onFrame(nanos) }

    /**
     * [from] moves the value first. [initial] is only for one the store
     * hasn't seen.
     */
    fun animate(id: Int, motion: SharedValueMotion, from: Double?, initial: Double) {
        counts[id] = count(id) + 1

        val start = from ?: SharedValueStore.current(id)?.toDouble() ?: initial

        // Off when animations are removed in the accessibility settings.
        if (!ValueAnimator.areAnimatorsEnabled()) {
            runs.remove(id)
            SharedValueStore.write(id, motion.restingPoint(start).toFloat())
            return
        }

        // A jump needs no frame, and lands with the elements PHP publishes
        // along with it.
        val velocity = if (from == null) runs[id]?.velocity ?: 0.0 else 0.0
        val run = SharedValueRun(motion, start, velocity)
        val ended = run.advance(0.0)
        SharedValueStore.write(id, run.value.toFloat())

        if (ended) {
            runs.remove(id)
        } else {
            runs[id] = run
            schedule()
        }
    }

    /** See [SharedValueStore.motionCount]. */
    fun count(id: Int): Int = counts[id] ?: 0

    fun stop(id: Int) {
        runs.remove(id)
    }

    private fun onFrame(nanos: Long) {
        scheduled = false
        val seconds = lastFrame?.let { (nanos - it) / 1e9 } ?: 0.0
        lastFrame = nanos

        val iterator = runs.entries.iterator()
        while (iterator.hasNext()) {
            val (id, run) = iterator.next()
            val ended = run.advance(seconds.coerceIn(0.0, LONGEST_FRAME))
            SharedValueStore.write(id, run.value.toFloat())
            if (ended) iterator.remove()
        }

        if (runs.isEmpty()) lastFrame = null else schedule()
    }

    private fun schedule() {
        if (scheduled) return
        scheduled = true
        Choreographer.getInstance().postFrameCallback(frame)
    }
}
