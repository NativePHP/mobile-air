package com.nativephp.mobile.ui.nativerender

import kotlin.math.abs
import kotlin.math.acos
import kotlin.math.asin
import kotlin.math.atan
import kotlin.math.atan2
import kotlin.math.ceil
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.floor
import kotlin.math.ln
import kotlin.math.max
import kotlin.math.min
import kotlin.math.pow
import kotlin.math.roundToInt
import kotlin.math.sin
import kotlin.math.sqrt
import kotlin.math.tan
import kotlin.math.truncate

/**
 * A `__sv:` reference from PHP, ready to be worked out every frame.
 *
 *   `__sv:42`                               the value itself
 *   `__sv:42|interp:0,200:1,0|clamp:0,1`    a chain of steps on it
 *   `__sv:1:0|__sv:2:5|mul:2|add`           value 1 + value 2 * 2
 *   `__sv:42|color:0,200:FF000000,00FFFFFF` a colour
 *
 * Each value goes on a stack. A step works on the top one, and one that needs
 * two numbers and carries none takes the top two. In a formula over several
 * values each id carries the number it has until native has one for it.
 *
 * A PHP function given to `map()` or `derive()` arrives as the same kind of
 * list. It has nothing to jump to or repeat, so it takes as long as it is.
 * True is 1 and false is 0; anything but 0 counts as true.
 *
 * iOS twin: `NativeRender/SharedValueFormula.swift`. PHP does the same sums
 * in `Functions/Program.php` and `SharedColor::value()`.
 */
internal class SharedValueFormula private constructor(
    /** Every value it reads. */
    val ids: IntArray,
    private val tokens: Array<Token>,
    /** The last step of a colour, which has no number to go on with. */
    private val colors: Colors?,
    private val slots: Int,
    /**
     * False with a step it doesn't know, from PHP code newer than the shell.
     * It then has no result, which leaves a prop at PHP's number for it.
     */
    private val isKnown: Boolean,
) {
    private sealed interface Token {
        /** A NaN for one without a number. */
        class Value(val initial: Double) : Token

        /** Goes on past the first or the last stop along the same line when told to. */
        class Interpolate(
            val input: DoubleArray,
            val output: DoubleArray,
            val goesBelow: Boolean,
            val goesAbove: Boolean,
        ) : Token
        class Clamp(val low: Double, val high: Double) : Token

        class Number(val number: Double) : Token
        class One(val step: OnOne) : Token

        /** A NaN for [by] takes the second number off the stack. */
        class Two(val step: OnTwo, val by: Double) : Token

        /** Puts a number under the top one. */
        class Under(val number: Double) : Token

        /** Takes a condition, and the numbers for true and for false. */
        object Choose : Token

        /** Keeps the top number for later, and gets it back. */
        class Keep(val slot: Int) : Token
        class Kept(val slot: Int) : Token
    }

    // Not Kotlin's own function types, which box every number.
    private fun interface OnOne {
        operator fun invoke(a: Double): Double
    }

    private fun interface OnTwo {
        operator fun invoke(a: Double, b: Double): Double
    }

    /** What the values are now, by id. NaN for one that has no number yet. */
    fun interface Numbers {
        fun of(id: Int): Double
    }

    private class Colors(val input: DoubleArray, val argb: LongArray)

    /**
     * What it came to last, and with which numbers. Many nodes can be bound
     * to one formula, and only the first to ask in a frame works it out.
     */
    private val latest = DoubleArray(ids.size)
    private var result = 0.0
    private var isWorkedOut = false

    // Made once, as it runs on every frame. Main thread only.
    private val stack = DoubleArray(tokens.size + 1)
    private val kept = DoubleArray(slots)

    /** NaN while a value has no number at all: neither [numbers] nor the reference knows one. */
    fun value(numbers: Numbers): Double {
        // Read them all first, so whoever reads observes every one of them
        // even when the first has no number yet.
        var isSame = isWorkedOut
        for (i in ids.indices) {
            val number = numbers.of(ids[i])
            // As bits, by which a NaN is the same as another.
            if (number.toRawBits() != latest[i].toRawBits()) {
                latest[i] = number
                isSame = false
            }
        }
        if (!isKnown) return Double.NaN

        if (!isSame) {
            result = workOut().let { if (it.isFinite()) it else Double.NaN }
            isWorkedOut = true
        }

        return result
    }

    private fun workOut(): Double {
        var next = 0
        var size = 0
        kept.fill(0.0)

        for (token in tokens) {
            when (token) {
                is Token.Value -> {
                    val number = latest[next++]
                    stack[size++] = if (number.isNaN()) token.initial else number
                    if (stack[size - 1].isNaN()) return Double.NaN
                    continue
                }
                is Token.Number -> {
                    stack[size++] = token.number
                    continue
                }
                is Token.Kept -> {
                    stack[size++] = kept[token.slot]
                    continue
                }
                else -> if (size == 0) return Double.NaN
            }

            val top = stack[size - 1]

            when (token) {
                is Token.Value, is Token.Number, is Token.Kept -> Unit
                is Token.Interpolate -> stack[size - 1] = token.at(top)
                is Token.Clamp -> stack[size - 1] = max(token.low, min(token.high, top))
                is Token.One -> stack[size - 1] = token.step(top)
                is Token.Two ->
                    if (!token.by.isNaN()) {
                        stack[size - 1] = token.step(top, token.by)
                    } else {
                        if (size < 2) return Double.NaN
                        size--
                        stack[size - 1] = token.step(stack[size - 1], top)
                    }
                is Token.Choose -> {
                    if (size < 3) return Double.NaN
                    size -= 2
                    stack[size - 1] = if (stack[size - 1] != 0.0) stack[size] else top
                }
                is Token.Under -> {
                    stack[size - 1] = token.number
                    stack[size++] = top
                }
                is Token.Keep -> kept[token.slot] = top
            }
        }

        return if (size == 0) Double.NaN else stack[size - 1]
    }

    /** ARGB, for a reference that ends in a colour. */
    fun color(numbers: Numbers): Int? {
        val stops = colors ?: return null
        val value = value(numbers)
        if (value.isNaN()) return null

        val next = nextStop(value, stops.input)
        if (next == 0) return stops.argb[0].toInt()
        if (next == stops.input.size) return stops.argb.last().toInt()
        val t = (value - stops.input[next - 1]) / (stops.input[next] - stops.input[next - 1])
        return mix(stops.argb[next - 1], stops.argb[next], t)
    }

    companion object {
        /** PHP refuses functions with more steps than this. */
        private const val MAX_SLOTS = 1000

        private val EXTENDS = setOf(null, "below", "above", "both")

        private fun truth(value: Boolean): Double = if (value) 1.0 else 0.0

        /** Steps on one number. */
        private val ONE: Map<String, OnOne> = mapOf(
            "not" to OnOne { a -> truth(a == 0.0) },
            "abs" to OnOne { a -> abs(a) },
            "sqrt" to OnOne { a -> sqrt(a) },
            "exp" to OnOne { a -> exp(a) },
            "log" to OnOne { a -> ln(a) },
            "sin" to OnOne { a -> sin(a) },
            "cos" to OnOne { a -> cos(a) },
            "tan" to OnOne { a -> tan(a) },
            "asin" to OnOne { a -> asin(a) },
            "acos" to OnOne { a -> acos(a) },
            "atan" to OnOne { a -> atan(a) },
            "floor" to OnOne { a -> floor(a) },
            "ceil" to OnOne { a -> ceil(a) },
            // Kotlin's own takes a half to the even number.
            "round" to OnOne { a -> if (a < 0) -floor(-a + 0.5) else floor(a + 0.5) },
            "trunc" to OnOne { a -> if (a.isFinite()) truncate(a) else 0.0 },
            "finite" to OnOne { a -> if (a.isFinite()) a else 0.0 },
        )

        /** Steps on two. */
        private val TWO: Map<String, OnTwo> = mapOf(
            "add" to OnTwo { a, b -> a + b },
            "sub" to OnTwo { a, b -> a - b },
            "mul" to OnTwo { a, b -> a * b },
            "div" to OnTwo { a, b -> if (b == 0.0) 0.0 else a / b },
            "mod" to OnTwo { a, b -> if (b == 0.0) 0.0 else a % b },
            "pow" to OnTwo { a, b -> a.pow(b) },
            // Adding 0 takes the minus off -0, which would turn an angle at rest around.
            "atan2" to OnTwo { a, b -> atan2(a + 0.0, b + 0.0) },
            "min" to OnTwo { a, b -> min(a, b) },
            "max" to OnTwo { a, b -> max(a, b) },
            "lt" to OnTwo { a, b -> truth(a < b) },
            "lte" to OnTwo { a, b -> truth(a <= b) },
            "gt" to OnTwo { a, b -> truth(a > b) },
            "gte" to OnTwo { a, b -> truth(a >= b) },
            "eq" to OnTwo { a, b -> truth(a == b) },
            "ne" to OnTwo { a, b -> truth(a != b) },
            "and" to OnTwo { a, b -> truth(a != 0.0 && b != 0.0) },
            "or" to OnTwo { a, b -> truth(a != 0.0 || b != 0.0) },
        )

        /** Null for a string that isn't a reference. */
        fun parse(ref: String): SharedValueFormula? {
            if (!ref.startsWith("__sv:")) return null

            val ids = mutableListOf<Int>()
            val tokens = mutableListOf<Token>()
            var colors: Colors? = null
            var slots = 0
            var isKnown = true

            for (part in ref.split("|")) {
                val fields = part.split(":")
                val args = fields.drop(1).map { it.split(",") }

                when (val op = fields[0]) {
                    "__sv" -> {
                        ids += args.firstOrNull()?.first()?.toIntOrNull() ?: return null
                        tokens += Token.Value(args.getOrNull(1)?.let { number(it.first()) } ?: Double.NaN)
                    }
                    "interp" -> {
                        if (args.size !in 2..3) continue
                        val input = args[0].mapNotNull(::number)
                        val output = args[1].mapNotNull(::number)
                        if (input.size < 2 || input.size != output.size) continue
                        val extend = args.getOrNull(2)?.first()
                        if (extend !in EXTENDS) isKnown = false
                        tokens += Token.Interpolate(
                            input.toDoubleArray(),
                            output.toDoubleArray(),
                            goesBelow = extend == "below" || extend == "both",
                            goesAbove = extend == "above" || extend == "both",
                        )
                    }
                    "clamp" -> {
                        val bounds = args.firstOrNull()?.mapNotNull(::number) ?: continue
                        if (bounds.size == 2) tokens += Token.Clamp(bounds[0], bounds[1])
                    }
                    "color" -> {
                        if (args.size != 2) continue
                        val input = args[0].mapNotNull(::number)
                        val argb = args[1].mapNotNull { it.toLongOrNull(16) }
                        if (input.size >= 2 && input.size == argb.size) {
                            colors = Colors(input.toDoubleArray(), argb.toLongArray())
                        }
                    }
                    "if" -> tokens += Token.Choose
                    "let", "get" -> {
                        val slot = args.firstOrNull()?.first()?.toIntOrNull() ?: return null
                        if (slot !in 0 until MAX_SLOTS) return null
                        slots = max(slots, slot + 1)
                        tokens += if (op == "let") Token.Keep(slot) else Token.Kept(slot)
                    }
                    else -> {
                        val number = args.firstOrNull()?.let { number(it.first()) }
                        if (args.isNotEmpty() && number == null) continue
                        val one = ONE[op]
                        val two = TWO[op]
                        when {
                            op == "number" && number != null -> tokens += Token.Number(number)
                            op == "under" && number != null -> tokens += Token.Under(number)
                            two != null -> tokens += Token.Two(two, number ?: Double.NaN)
                            one != null -> tokens += Token.One(one)
                            else -> isKnown = false
                        }
                    }
                }
            }

            return SharedValueFormula(ids.toIntArray(), tokens.toTypedArray(), colors, slots, isKnown)
        }

        /**
         * The first stop at or past [v]: 0 up to the first one, and one
         * after the last for a [v] past them all. PHP sends them in rising
         * order.
         */
        private fun nextStop(v: Double, input: DoubleArray): Int {
            for (i in input.indices) if (v <= input[i]) return i
            return input.size
        }

        private fun Token.Interpolate.at(v: Double): Double {
            var next = nextStop(v, input)
            if (next == 0) {
                if (!goesBelow || input[0] == input[1]) return output[0]
                next = 1
            } else if (next == input.size) {
                if (!goesAbove || input[next - 1] == input[next - 2]) return output[next - 1]
                next--
            }
            val t = (v - input[next - 1]) / (input[next] - input[next - 1])
            return output[next - 1] + t * (output[next] - output[next - 1])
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

/**
 * Parsed references, as each is worked out on every frame.
 *
 * Values made in `render()` bring new ids with every publish, so the one that
 * went longest without being asked for makes way. A screen can have up to
 * [limit] bound props without any of them being parsed again while it moves.
 */
internal class SharedValueFormulaCache(private val limit: Int = 2048) {
    private val formulas = object : LinkedHashMap<String, SharedValueFormula>(64, 0.75f, true) {
        override fun removeEldestEntry(eldest: MutableMap.MutableEntry<String, SharedValueFormula>): Boolean =
            size > limit
    }

    /** How many references it had to parse. */
    var parsed = 0
        private set

    fun formula(ref: String): SharedValueFormula? {
        formulas[ref]?.let { return it }
        val formula = SharedValueFormula.parse(ref) ?: return null
        parsed++
        formulas[ref] = formula
        return formula
    }
}
