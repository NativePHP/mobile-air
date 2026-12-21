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
    val ids: List<Int>,
    private val tokens: List<Token>,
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
        class Value(val initial: Double?) : Token
        class Interpolate(val input: List<Double>, val output: List<Double>) : Token
        class Clamp(val low: Double, val high: Double) : Token

        class Number(val number: Double) : Token
        class One(val step: (Double) -> Double) : Token

        /** A null [by] takes the second number off the stack. */
        class Two(val step: (Double, Double) -> Double, val by: Double?) : Token

        /** Puts a number under the top one. */
        class Under(val number: Double) : Token

        /** Takes a condition, and the numbers for true and for false. */
        object Choose : Token

        /** Keeps the top number for later, and gets it back. */
        class Keep(val slot: Int) : Token
        class Kept(val slot: Int) : Token
    }

    private class Colors(val input: List<Double>, val argb: List<Long>)

    /** Null while a value has no number at all: neither [read] nor the reference knows one. */
    fun value(read: (Int) -> Double?): Double? {
        // Read them all first, so whoever reads observes every one of them
        // even when the first has no number yet.
        val current = ids.map(read)
        if (!isKnown) return null

        var next = 0
        val stack = ArrayDeque<Double>()
        val kept = DoubleArray(slots)

        for (token in tokens) {
            val top = when (token) {
                is Token.Value -> {
                    stack.addLast(current[next++] ?: token.initial ?: return null)
                    continue
                }
                is Token.Number -> {
                    stack.addLast(token.number)
                    continue
                }
                is Token.Kept -> {
                    stack.addLast(kept[token.slot])
                    continue
                }
                else -> stack.removeLastOrNull() ?: return null
            }

            stack.addLast(
                when (token) {
                    is Token.Value, is Token.Number, is Token.Kept -> top
                    is Token.Interpolate -> {
                        val (from, to, t) = place(top, token.input)
                        token.output[from] + t * (token.output[to] - token.output[from])
                    }
                    is Token.Clamp -> max(token.low, min(token.high, top))
                    is Token.One -> token.step(top)
                    is Token.Two ->
                        if (token.by != null) token.step(top, token.by)
                        else token.step(stack.removeLastOrNull() ?: return null, top)
                    is Token.Choose -> {
                        val then = stack.removeLastOrNull() ?: return null
                        val condition = stack.removeLastOrNull() ?: return null
                        if (condition != 0.0) then else top
                    }
                    is Token.Under -> top.also { stack.addLast(token.number) }
                    is Token.Keep -> top.also { kept[token.slot] = it }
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
        /** PHP refuses functions with more steps than this. */
        private const val MAX_SLOTS = 1000

        private fun truth(value: Boolean): Double = if (value) 1.0 else 0.0

        /** Steps on one number. */
        private val ONE: Map<String, (Double) -> Double> = mapOf(
            "not" to { a -> truth(a == 0.0) },
            "abs" to { a -> abs(a) },
            "sqrt" to { a -> sqrt(a) },
            "exp" to { a -> exp(a) },
            "log" to { a -> ln(a) },
            "sin" to { a -> sin(a) },
            "cos" to { a -> cos(a) },
            "tan" to { a -> tan(a) },
            "asin" to { a -> asin(a) },
            "acos" to { a -> acos(a) },
            "atan" to { a -> atan(a) },
            "floor" to { a -> floor(a) },
            "ceil" to { a -> ceil(a) },
            // Kotlin's own takes a half to the even number.
            "round" to { a -> if (a < 0) -floor(-a + 0.5) else floor(a + 0.5) },
            "trunc" to { a -> if (a.isFinite()) truncate(a) else 0.0 },
            "finite" to { a -> if (a.isFinite()) a else 0.0 },
        )

        /** Steps on two. */
        private val TWO: Map<String, (Double, Double) -> Double> = mapOf(
            "add" to { a, b -> a + b },
            "sub" to { a, b -> a - b },
            "mul" to { a, b -> a * b },
            "div" to { a, b -> if (b == 0.0) 0.0 else a / b },
            "mod" to { a, b -> if (b == 0.0) 0.0 else a % b },
            "pow" to { a, b -> a.pow(b) },
            // Adding 0 takes the minus off -0, which would turn an angle at rest around.
            "atan2" to { a, b -> atan2(a + 0.0, b + 0.0) },
            "min" to { a, b -> min(a, b) },
            "max" to { a, b -> max(a, b) },
            "lt" to { a, b -> truth(a < b) },
            "lte" to { a, b -> truth(a <= b) },
            "gt" to { a, b -> truth(a > b) },
            "gte" to { a, b -> truth(a >= b) },
            "eq" to { a, b -> truth(a == b) },
            "ne" to { a, b -> truth(a != b) },
            "and" to { a, b -> truth(a != 0.0 && b != 0.0) },
            "or" to { a, b -> truth(a != 0.0 || b != 0.0) },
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
                            two != null -> tokens += Token.Two(two, number)
                            one != null -> tokens += Token.One(one)
                            else -> isKnown = false
                        }
                    }
                }
            }

            return SharedValueFormula(ids, tokens, colors, slots, isKnown)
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
