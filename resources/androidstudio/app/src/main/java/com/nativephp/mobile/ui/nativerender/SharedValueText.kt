package com.nativephp.mobile.ui.nativerender

import kotlin.math.abs
import kotlin.math.floor
import kotlin.math.min

/**
 * A number written out as PHP's `SharedValue::text()` and `time()` say, for a
 * text that counts along with a shared value.
 *
 * iOS twin: `NativeRender/SharedValueText.swift`. PHP writes the same in
 * `SharedText::value()`.
 */
class SharedValueText(
    decimals: Int = 0,
    private val prefix: String = "",
    private val suffix: String = "",
    private val separator: String = "",
    private val point: String = ".",
    private val isTime: Boolean = false,
) {
    private val decimals = decimals.coerceIn(0, MAX_DECIMALS)

    constructor(props: GenericProps) : this(
        decimals = props.getInt("text_decimals", 0),
        prefix = props.getString("text_prefix", ""),
        suffix = props.getString("text_suffix", ""),
        separator = props.getString("text_separator", ""),
        point = props.getString("text_point", "."),
        isTime = props.getString("text_style", "") == "time",
    )

    fun string(number: Double): String {
        if (!number.isFinite()) return ""

        var scale = 1L
        repeat(decimals) { scale *= 10 }

        val size = min(LARGEST, abs(number) * scale)
        // A clock says 0:59 until the minute is up.
        val units = floor(if (isTime) size + 1e-6 else size + 0.5).toLong()
        val whole = units / scale
        val fraction = if (decimals == 0) "" else point + (units % scale).toString().padStart(decimals, '0')

        return (if (number < 0 && units > 0) "-" else "") + prefix +
            (if (isTime) clock(whole) else grouped(whole)) + fraction + suffix
    }

    private fun clock(seconds: Long): String {
        fun two(number: Long) = number.toString().padStart(2, '0')
        val minutes = seconds / 60
        return if (minutes < 60) "$minutes:${two(seconds % 60)}"
        else "${minutes / 60}:${two(minutes % 60)}:${two(seconds % 60)}"
    }

    private fun grouped(number: Long): String {
        val digits = number.toString()
        if (separator.isEmpty() || digits.length <= 3) return digits

        return buildString {
            digits.forEachIndexed { index, digit ->
                if (index > 0 && (digits.length - index) % 3 == 0) append(separator)
                append(digit)
            }
        }
    }

    private companion object {
        const val MAX_DECIMALS = 6

        /** Whole numbers are exact in a Double up to here. */
        const val LARGEST = 9.0e15
    }
}

/**
 * The text bound with `:text`, or null when nothing is. PHP's own text is for
 * a value without a number.
 */
fun SharedValueStore.boundText(props: GenericProps): String? {
    val ref = props.getString("text_sv", "")
    if (ref.isEmpty()) return null
    return number(ref)?.let { SharedValueText(props).string(it) } ?: props.getString("text", "")
}
