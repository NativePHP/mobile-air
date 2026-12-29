package com.nativephp.mobile.ui.nativerender

import android.animation.ValueAnimator
import android.view.Choreographer
import org.json.JSONObject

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

    /**
     * What PHP waits for on a value: sent back once its motion has ended, and
     * dropped when something else takes the value over.
     */
    private val tokens = mutableMapOf<Int, String>()

    /** How fast something else is moving a value, for a motion that takes over from it. */
    private val speeds = mutableMapOf<Int, SharedValueSpeed>()
    private var lastFrame: Long? = null
    private var scheduled = false

    /** The app isn't showing. The screen's refreshes keep coming then, and would keep the phone busy. */
    private var paused = false
    private val frame = Choreographer.FrameCallback { nanos -> onFrame(nanos) }

    /**
     * [from] moves the value first. [initial] is only for one the store
     * hasn't seen. With a [token], PHP hears of it when the motion ends.
     */
    fun animate(id: Int, motion: SharedValueMotion, from: Double?, initial: Double, token: String? = null) {
        counts[id] = count(id) + 1
        if (token == null) tokens.remove(id) else tokens[id] = token

        val start = from ?: SharedValueStore.current(id)?.toDouble() ?: initial
        val moving = runs[id]?.velocity ?: speeds[id]?.current(now()) ?: 0.0
        val velocity = if (from == null) moving else 0.0
        speeds.remove(id)

        // Off when animations are removed in the accessibility settings.
        if (!motion.essential && !ValueAnimator.areAnimatorsEnabled()) {
            runs.remove(id)
            SharedValueStore.write(id, motion.restingPoint(start, velocity).toFloat())
            finish(id)
            return
        }

        // A jump needs no frame, and lands with the elements PHP publishes
        // along with it.
        val run = SharedValueRun(motion, start, velocity)
        val ended = run.advance(0.0)
        SharedValueStore.write(id, run.value.toFloat())

        if (ended) {
            runs.remove(id)
            finish(id)
        } else {
            runs[id] = run
            schedule()
        }
    }

    /** See [SharedValueStore.motionCount]. */
    fun count(id: Int): Int = counts[id] ?: 0

    fun stop(id: Int) {
        runs.remove(id)
        tokens.remove(id)
    }

    /** Something else wrote the value, which ends its motion. */
    fun takenOver(id: Int, value: Float) {
        stop(id)
        speeds.getOrPut(id) { SharedValueSpeed(value.toDouble(), now()) }.movedTo(value.toDouble(), now())
    }

    private fun now(): Double = System.nanoTime() / 1e9

    private fun finish(id: Int) {
        val token = tokens.remove(id) ?: return
        NativeElementBridge.sendNativeEvent("__sharedValueFinished", JSONObject().put("token", token).toString())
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
            if (ended) {
                iterator.remove()
                finish(id)
            }
        }

        if (runs.isEmpty()) lastFrame = null else schedule()
    }

    /** The motions wait where they are while the app isn't showing. */
    fun pause() {
        paused = true
        scheduled = false
        lastFrame = null
        Choreographer.getInstance().removeFrameCallback(frame)
    }

    fun resume() {
        paused = false
        if (runs.isNotEmpty()) schedule()
    }

    private fun schedule() {
        if (scheduled || paused) return
        scheduled = true
        Choreographer.getInstance().postFrameCallback(frame)
    }
}
