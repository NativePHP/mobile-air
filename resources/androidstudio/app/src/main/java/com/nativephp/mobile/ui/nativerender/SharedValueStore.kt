package com.nativephp.mobile.ui.nativerender

import androidx.compose.runtime.Composable
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf
import kotlin.math.max
import kotlin.math.min

/**
 * Per-process registry of numeric values that live on the UI thread and
 * can be driven by gestures, animations, or other UI-thread sources.
 * PHP only seeds initial values and consumes discrete callbacks — no
 * per-frame roundtrips.
 *
 * Each value is keyed by an integer ID assigned by the PHP `SharedValue`
 * class. The wire format encodes references as `__sv:{id}` strings,
 * optionally with a formula chain (`|interp:0,200:1,0|clamp:0,1`).
 *
 * Reads happen in @Composable scope so Compose tracks the dependency
 * via `mutableStateOf` and recomposes the reader at native framerate
 * when the value changes.
 */
object SharedValueStore {
    /**
     * Null until something gives the value a number. An entry is made on the
     * first read, so whoever reads an id before it has a number recomposes
     * once it gets one.
     */
    private val values = mutableMapOf<Int, MutableState<Float?>>()

    private fun entry(id: Int): MutableState<Float?> =
        values.getOrPut(id) { mutableStateOf(null) }

    /** Take the value over: a motion PHP started on it ends. */
    fun set(id: Int, value: Float) {
        SharedValueAnimator.stop(id)
        write(id, value)
    }

    /**
     * How many motions PHP has started on the value, jumps included. An
     * animation of a renderer's own, such as a drag settling after the
     * finger lifted, gives way once this is no longer what it was when it
     * began: its next [set] would end PHP's motion.
     */
    fun motionCount(id: Int): Int = SharedValueAnimator.count(id)

    /** [set] for the animator itself. */
    internal fun write(id: Int, value: Float) {
        entry(id).value = value
    }

    /** Seed an initial value if it has no number yet. */
    fun seed(id: Int, value: Float) {
        val entry = entry(id)
        if (entry.value == null) entry.value = value
    }

    fun valueOf(id: Int): Float = current(id) ?: 0f

    /** Null for an id nothing has given a number yet. */
    fun current(id: Int): Float? = entry(id).value

    /**
     * Evaluate a wire-encoded reference (`__sv:42|interp:0,200:1,0`)
     * against the current store. Returns null if the string isn't a
     * `__sv:` reference.
     *
     * `initial` is returned as it is while the id has no number yet —
     * callers pass the literal snapshot PHP wrote alongside the
     * binding, so a wire-fresh id (e.g. right after a re-render minted a
     * new SharedValue) renders at its initial value instead of
     * collapsing to 0. PHP has already run the formula chain on it, so
     * the chain is not applied a second time.
     *
     * Must be called from @Composable scope — the underlying
     * `mutableStateOf.value` read is what subscribes the caller for
     * recomposition.
     */
    @Composable
    fun evaluate(ref: String, initial: Float = 0f): Float? {
        if (!ref.startsWith("__sv:")) return null
        val parts = ref.split("|")
        if (parts.isEmpty()) return null

        val idStr = parts[0].removePrefix("__sv:")
        val id = idStr.toIntOrNull() ?: return null

        // Read MutableState here — subscribes the calling @Composable.
        var current: Float = current(id) ?: return initial

        for (step in parts.drop(1)) {
            val seg = step.split(":")
            val op = seg.firstOrNull() ?: continue
            val args = seg.drop(1)
            current = when (op) {
                "interp" -> {
                    if (args.size != 2) current
                    else {
                        val input = args[0].split(",").mapNotNull { it.toFloatOrNull() }
                        val output = args[1].split(",").mapNotNull { it.toFloatOrNull() }
                        if (input.size >= 2 && input.size == output.size) interp(current, input, output)
                        else current
                    }
                }
                "clamp" -> {
                    if (args.size != 1) current
                    else {
                        val bounds = args[0].split(",").mapNotNull { it.toFloatOrNull() }
                        if (bounds.size == 2) max(bounds[0], min(bounds[1], current))
                        else current
                    }
                }
                "mul" -> args.firstOrNull()?.toFloatOrNull()?.let { current * it } ?: current
                "add" -> args.firstOrNull()?.toFloatOrNull()?.let { current + it } ?: current
                else  -> current
            }
        }

        return current
    }

    /** Any number of stops, which PHP sends in rising order. */
    private fun interp(v: Float, input: List<Float>, output: List<Float>): Float {
        if (v <= input[0]) return output[0]
        for (i in 1 until input.size) {
            if (v <= input[i]) {
                val t = (v - input[i - 1]) / (input[i] - input[i - 1])
                return output[i - 1] + t * (output[i] - output[i - 1])
            }
        }
        return output.last()
    }
}
