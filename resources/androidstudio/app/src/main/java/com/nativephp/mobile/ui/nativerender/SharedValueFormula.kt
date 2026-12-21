package com.nativephp.mobile.ui.nativerender

import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt

/**
 * A `__sv:` reference from PHP, ready to be worked out every frame.
 *
 *   `__sv:42`                               the value itself
 *   `__sv:42|interp:0,200:1,0|clamp:0,1`    a chain of steps on it
 *   `__sv:1:0|__sv:2:5|mul:2|add`           value 1 + value 2 * 2
 *   `__sv:42|color:0,200:FF000000,00FFFFFF` a colour
 *
 * Each value goes on a stack. A step works on the top one, and one without
 * an argument takes the top two. In a formula over several values each id
 * carries the number it has until native has one for it.
 *
 * iOS twin: `NativeRender/SharedValueFormula.swift`. PHP does the same sums
 * in `SharedValue::value()` and `SharedColor::value()`.
 */
internal class SharedValueFormula private constructor(
    /** Every value it reads. */
    val ids: List<Int>,
    private val tokens: List<Token>,
    /** The last step of a colour, which has no number to go on with. */
    private val colors: Colors?,
) {
    private sealed interface Token {
        class Value(val initial: Double?) : Token
        class Interpolate(val input: List<Double>, val output: List<Double>) : Token
        class Clamp(val low: Double, val high: Double) : Token

        /** A null [by] takes the second number off the stack. */
        class Math(val operation: (Double, Double) -> Double, val by: Double?) : Token
    }

    private class Colors(val input: List<Double>, val argb: List<Long>)

    /** Null while a value has no number at all: neither [read] nor the reference knows one. */
    fun value(read: (Int) -> Double?): Double? {
        // Read them all first, so whoever reads observes every one of them
        // even when the first has no number yet.
        val current = ids.map(read)
        var next = 0
        val stack = ArrayDeque<Double>()

        for (token in tokens) {
            if (token is Token.Value) {
                stack.addLast(current[next++] ?: token.initial ?: return null)
                continue
            }

            val top = stack.removeLastOrNull() ?: return null
            stack.addLast(
                when (token) {
                    is Token.Value -> top
                    is Token.Interpolate -> {
                        val (from, to, t) = place(top, token.input)
                        token.output[from] + t * (token.output[to] - token.output[from])
                    }
                    is Token.Clamp -> max(token.low, min(token.high, top))
                    is Token.Math ->
                        if (token.by != null) token.operation(top, token.by)
                        else token.operation(stack.removeLastOrNull() ?: return null, top)
                },
            )
        }

        return stack.lastOrNull()?.takeIf { it.isFinite() }
    }

    /** ARGB, for a reference that ends in a colour. */
    fun color(read: (Int) -> Double?): Int? {
        val stops = colors ?: return null
        val (from, to, t) = place(value(read) ?: return null, stops.input)
        return mix(stops.argb[from], stops.argb[to], t)
    }

    companion object {
        private val OPERATIONS: Map<String, (Double, Double) -> Double> = mapOf(
            "add" to { a, b -> a + b },
            "sub" to { a, b -> a - b },
            "mul" to { a, b -> a * b },
            "div" to { a, b -> if (b == 0.0) 0.0 else a / b },
            "min" to { a, b -> min(a, b) },
            "max" to { a, b -> max(a, b) },
        )

        /**
         * Null for a string that isn't a reference. A step it can't read is
         * left out, as a shell older than the PHP code would need.
         */
        fun parse(ref: String): SharedValueFormula? {
            if (!ref.startsWith("__sv:")) return null

            val ids = mutableListOf<Int>()
            val tokens = mutableListOf<Token>()
            var colors: Colors? = null

            for (part in ref.split("|")) {
                val fields = part.split(":")
                val args = fields.drop(1).map { it.split(",") }

                when (val op = fields[0]) {
                    "__sv" -> {
                        ids += args.firstOrNull()?.first()?.toIntOrNull() ?: return null
                        tokens += Token.Value(args.getOrNull(1)?.let { number(it.first()) })
                    }
                    "interp" -> {
                        if (args.size != 2) continue
                        val input = args[0].mapNotNull(::number)
                        val output = args[1].mapNotNull(::number)
                        if (input.size >= 2 && input.size == output.size) tokens += Token.Interpolate(input, output)
                    }
                    "clamp" -> {
                        val bounds = args.firstOrNull()?.mapNotNull(::number) ?: continue
                        if (bounds.size == 2) tokens += Token.Clamp(bounds[0], bounds[1])
                    }
                    "color" -> {
                        if (args.size != 2) continue
                        val input = args[0].mapNotNull(::number)
                        val argb = args[1].mapNotNull { it.toLongOrNull(16) }
                        if (input.size >= 2 && input.size == argb.size) colors = Colors(input, argb)
                    }
                    else -> {
                        val operation = OPERATIONS[op] ?: continue
                        val by = args.firstOrNull()?.let { number(it.first()) }
                        if (args.isEmpty() || by != null) tokens += Token.Math(operation, by)
                    }
                }
            }

            return SharedValueFormula(ids, tokens, colors)
        }

        /**
         * The stops [v] lies between, and how far along. Any number of
         * stops, which PHP sends in rising order.
         */
        private fun place(v: Double, input: List<Double>): Triple<Int, Int, Double> {
            if (v <= input[0]) return Triple(0, 0, 0.0)
            for (i in 1 until input.size) {
                if (v <= input[i]) return Triple(i - 1, i, (v - input[i - 1]) / (input[i] - input[i - 1]))
            }
            return Triple(input.lastIndex, input.lastIndex, 0.0)
        }

        /** Weighted by opacity, so a fade from transparent has no black in it. */
        private fun mix(from: Long, to: Long, t: Double): Int {
            val fromAlpha = (from shr 24) * (1 - t)
            val toAlpha = (to shr 24) * t
            val alpha = fromAlpha + toAlpha
            if (alpha <= 0) return 0

            return intArrayOf(16, 8, 0).fold(alpha.roundToInt() shl 24) { mixed, shift ->
                val channel = (from shr shift and 0xFF) * fromAlpha + (to shr shift and 0xFF) * toAlpha
                mixed or ((channel / alpha).roundToInt() shl shift)
            }
        }

        private fun number(string: String): Double? = string.toDoubleOrNull()?.takeIf { it.isFinite() }
    }
}
