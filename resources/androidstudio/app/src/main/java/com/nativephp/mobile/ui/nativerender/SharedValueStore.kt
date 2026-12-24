package com.nativephp.mobile.ui.nativerender

import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf

/**
 * Per-process registry of numeric values that live on the UI thread and
 * can be driven by gestures, animations, or other UI-thread sources.
 * PHP only seeds initial values and consumes discrete callbacks — no
 * per-frame roundtrips.
 *
 * Each value is keyed by an integer ID assigned by the PHP `SharedValue`
 * class. The wire format encodes references as `__sv:{id}` strings,
 * optionally with a formula (see [SharedValueFormula]).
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
        SharedValueAnimator.takenOver(id, value)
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
        SharedValueWatcher.written(id)
    }

    /** The value as a state, as plugins made for older versions read and write it. */
    @Deprecated("Read it with valueOf(id), and write it with set(id, value).", ReplaceWith("valueOf(id)"))
    fun get(id: Int): MutableState<Float> = object : MutableState<Float> {
        override var value: Float
            get() = valueOf(id)
            set(value) = SharedValueStore.set(id, value)

        override fun component1(): Float = value
        override fun component2(): (Float) -> Unit = { value = it }
    }

    /** Seed an initial value if it has no number yet. */
    fun seed(id: Int, value: Float) {
        val entry = entry(id)
        if (entry.value == null) write(id, value)
    }

    fun valueOf(id: Int): Float = current(id) ?: 0f

    /** Null for an id nothing has given a number yet. */
    fun current(id: Int): Float? = entry(id).value

    /**
     * Work out a wire-encoded reference (see [SharedValueFormula]) with the
     * current values. Returns null if the string isn't a `__sv:` reference.
     *
     * `initial` is returned as it is while the id has no number yet —
     * callers pass the literal snapshot PHP wrote alongside the
     * binding, so a wire-fresh id (e.g. right after a re-render minted a
     * new SharedValue) renders at its initial value instead of
     * collapsing to 0. PHP has already run the formula chain on it, so
     * the chain is not applied a second time.
     *
     * The `mutableStateOf.value` read subscribes the caller: read it in a
     * composable to recompose, or in a layout or draw block to only run
     * that again.
     */
    fun evaluate(ref: String, initial: Float = 0f): Float? {
        val formula = formula(ref) ?: return null
        val value = formula.value(numbers)
        return if (value.isNaN()) initial else value.toFloat()
    }

    /**
     * The value bound to a prop, or null when nothing is. [initial] is for a
     * value without a number; by default PHP's snapshot in the prop itself.
     */
    fun bound(prop: String, props: GenericProps, initial: Float? = null): Float? {
        val ref = props.getString("${prop}_sv", "")
        return if (ref.isEmpty()) null else evaluate(ref, initial ?: props.getFloat(prop, 0f))
    }

    /** The colour bound to a prop as ARGB, or null when nothing is. */
    fun boundColor(prop: String, props: GenericProps, initial: Int): Int? {
        val ref = props.getString("${prop}_sv", "")
        val formula = (if (ref.isEmpty()) null else formula(ref)) ?: return null
        return formula.color(numbers) ?: initial
    }

    /** The number behind a reference, or null while its value has none. */
    fun number(ref: String): Double? =
        (if (ref.isEmpty()) null else formula(ref))?.value(numbers)?.takeIf { it.isFinite() }

    internal val numbers = SharedValueFormula.Numbers { id ->
        if (id < 0) SharedValueSources.isRead(id)
        current(id)?.toDouble() ?: Double.NaN
    }

    private val formulas = SharedValueFormulaCache()

    private fun formula(ref: String): SharedValueFormula? = formulas.formula(ref)
}
