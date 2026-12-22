package com.nativephp.mobile.ui.nativerender

import kotlin.math.abs
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.ln
import kotlin.math.max
import kotlin.math.min
import kotlin.math.sin
import kotlin.math.sqrt
import org.json.JSONArray
import org.json.JSONObject

/**
 * A motion as PHP describes it (`Native\Mobile\Edge\Motion`): steps played
 * in order, for a number of rounds.
 *
 * iOS twin: `NativeRender/SharedValueMotion.swift`. Keep the two in step, so
 * a motion looks the same on both.
 *
 * @property times null repeats forever
 * @property wait seconds before the first round
 * @property essential plays with animations removed too
 */
internal class SharedValueMotion private constructor(
    val steps: List<Step>,
    val times: Int?,
    val reverse: Boolean,
    val wait: Double,
    val essential: Boolean,
) {
    sealed interface Step {
        /** Null for a step that isn't given where to end. */
        val target: Double? get() = null
        val takesTime: Boolean

        fun headingFor(target: Double): Step = this

        /** Seconds. */
        class Timing(override val target: Double, val duration: Double, val easing: SharedValueEasing) : Step {
            override val takesTime get() = duration > 0
            override fun headingFor(target: Double) = Timing(target, duration, easing)
        }

        /**
         * Without a velocity it carries on at the speed the value has.
         * Without [overshoot] it ends the moment it gets to its target.
         */
        class Spring(
            override val target: Double,
            val stiffness: Double,
            val damping: Double,
            val mass: Double,
            val velocity: Double?,
            val overshoot: Boolean = true,
        ) : Step {
            override val takesTime get() = true
            override fun headingFor(target: Double) = Spring(target, stiffness, damping, mass, velocity, overshoot)
        }

        /**
         * Slows down from a speed, by default the one the value has. [rate]
         * is how much of it goes per second, as the exponent of e. With a
         * [rubberBand] it runs past its limits and springs back to them.
         */
        class Decay(
            val velocity: Double?,
            val rate: Double,
            val low: Double?,
            val high: Double?,
            val rubberBand: Boolean = false,
        ) : Step {
            override val takesTime get() = true

            fun end(start: Double, velocity: Double): Double = clamp(start + velocity / rate)

            fun clamp(value: Double): Double =
                max(low ?: Double.NEGATIVE_INFINITY, min(high ?: Double.POSITIVE_INFINITY, value))
        }

        class Wait(val duration: Double) : Step {
            override val takesTime get() = duration > 0
        }
    }

    /**
     * Where a phone with animations removed puts a value that starts at
     * [start]: where the motion ends, or where it is for one that never does.
     */
    fun restingPoint(start: Double, velocity: Double = 0.0): Double {
        val rounds = times ?: return start
        if (reverse && rounds % 2 == 0) return start
        return steps.foldIndexed(start) { index, point, step ->
            when (step) {
                is Step.Decay -> step.end(point, step.velocity ?: if (index == 0 && wait == 0.0) velocity else 0.0)
                else -> step.target ?: point
            }
        }
    }

    companion object {
        const val MAX_STEPS = 64

        /**
         * Null for anything PHP's `Motion` wouldn't have sent. Script in a
         * web view can call the bridge too, so the numbers are checked again
         * here.
         */
        fun parse(parameters: Map<String, Any>): SharedValueMotion? {
            val raw = parameters["steps"] as? JSONArray ?: return null
            if (raw.length() !in 1..MAX_STEPS) return null

            val steps = (0 until raw.length()).map { step(raw.optJSONObject(it) ?: return null) ?: return null }

            val times = (parameters["times"] as? Number)?.toInt() ?: 1
            if (times < 0 || (times != 1 && steps.none { it.takesTime })) return null

            val wait = number(parameters["wait"]) ?: 0.0
            if (wait < 0) return null

            // Nothing says where a decay began, so it can't play back to there.
            val reverse = parameters["reverse"] as? Boolean ?: false
            if (reverse && steps.any { it is Step.Decay }) return null

            return SharedValueMotion(
                steps = steps,
                times = times.takeIf { it != 0 },
                reverse = reverse,
                wait = wait / 1000,
                essential = parameters["essential"] as? Boolean ?: false,
            )
        }

        fun number(value: Any?): Double? = (value as? Number)?.toDouble()?.takeIf { it.isFinite() }

        private fun step(raw: JSONObject): Step? {
            when (raw.optString("kind")) {
                "timing" -> {
                    val to = number(raw.opt("to")) ?: return null
                    val ms = number(raw.opt("ms"))?.takeIf { it >= 0 } ?: return null
                    return Step.Timing(to, ms / 1000, SharedValueEasing.parse(raw) ?: return null)
                }
                "spring" -> {
                    val to = number(raw.opt("to")) ?: return null
                    val stiffness = number(raw.opt("stiffness"))?.takeIf { it > 0 } ?: return null
                    val damping = number(raw.opt("damping"))?.takeIf { it > 0 } ?: return null
                    val mass = number(raw.opt("mass"))?.takeIf { it > 0 } ?: return null
                    return Step.Spring(
                        to, stiffness, damping, mass, number(raw.opt("velocity")), raw.optBoolean("overshoot", true),
                    )
                }
                "decay" -> {
                    val deceleration = number(raw.opt("deceleration"))?.takeIf { it > 0 && it < 1 } ?: return null
                    val low = number(raw.opt("min"))
                    val high = number(raw.opt("max"))
                    if (low != null && high != null && low > high) return null
                    return Step.Decay(
                        number(raw.opt("velocity")), -1000 * ln(deceleration), low, high, raw.optBoolean("rubberBand"),
                    )
                }
                "wait" -> return Step.Wait((number(raw.opt("ms"))?.takeIf { it >= 0 } ?: return null) / 1000)
                else -> return null
            }
        }
    }
}

/**
 * One motion being played. Knows nothing about clocks or views: whoever
 * drives it says how much time went by.
 */
internal class SharedValueRun(
    private val motion: SharedValueMotion,
    private val start: Double,
    velocity: Double = 0.0,
) {
    var value = start
        private set

    /** Units per second. */
    var velocity = velocity
        private set

    private var steps = motion.steps
    private var waiting = motion.wait
    private var backwards = false
    private var roundsDone = 0
    private var index = 0
    private var stepStart = start
    private var stepVelocity = velocity
    private var elapsed = 0.0

    /** Play [seconds] more. True once the motion has ended. */
    fun advance(seconds: Double): Boolean {
        var time = seconds

        if (waiting > 0) {
            velocity = 0.0
            if (time < waiting) {
                waiting -= time
                return false
            }
            time -= waiting
            waiting = 0.0
            stepVelocity = 0.0
        }

        elapsed += time

        repeat(STEPS_PER_ADVANCE) {
            val left = playStep() ?: return false

            index++
            if (index == steps.size) {
                roundsDone++
                if (motion.times != null && roundsDone >= motion.times) return true
                startRound()
            }

            stepStart = value
            stepVelocity = velocity
            elapsed = left
        }

        elapsed = 0.0
        return false
    }

    /**
     * Place the value [elapsed] into the current step. Returns the time left
     * over once the step is done, null while it isn't.
     */
    private fun playStep(): Double? {
        when (val step = steps[index]) {
            is SharedValueMotion.Step.Wait -> {
                velocity = 0.0
                return if (elapsed >= step.duration) elapsed - step.duration else null
            }
            is SharedValueMotion.Step.Timing -> {
                val distance = step.target - stepStart
                if (elapsed >= step.duration) {
                    value = step.target
                    velocity = if (step.duration > 0) distance * step.easing.slope(1.0) / step.duration else 0.0
                    return elapsed - step.duration
                }
                val progress = elapsed / step.duration
                value = stepStart + distance * step.easing.value(progress)
                velocity = distance * step.easing.slope(progress) / step.duration
                return null
            }
            is SharedValueMotion.Step.Spring -> {
                val offset = stepStart - step.target
                val state = springState(offset, step.velocity ?: stepVelocity, step, elapsed)
                if (!state.settled && (step.overshoot || state.offset * offset > 0)) {
                    value = step.target + state.offset
                    velocity = state.velocity
                    return null
                }
                value = step.target
                velocity = 0.0
                return 0.0
            }
            is SharedValueMotion.Step.Decay -> {
                val v0 = step.velocity ?: stepVelocity
                val left = exp(-step.rate * elapsed)
                val position = stepStart + v0 / step.rate * (1 - left)
                val bounded = step.clamp(position)
                if (step.rubberBand && (bounded != position || step.clamp(stepStart) != stepStart)) {
                    return playRubberBand(step, v0)
                }
                // Done at a limit, or a thousandth from where it is going.
                if (v0 != 0.0 && left > 0.001 && bounded == position) {
                    value = position
                    velocity = v0 * left
                    return null
                }
                value = if (bounded != position) bounded else step.end(stepStart, v0)
                velocity = 0.0
                return 0.0
            }
        }
    }

    /** A decay that is, or began, past a limit. It springs back with the speed it had there. */
    private fun playRubberBand(step: SharedValueMotion.Step.Decay, v0: Double): Double? {
        val nearest = step.clamp(stepStart)
        val limit = if (nearest != stepStart) nearest else step.end(stepStart, v0)
        // How much of the speed was left at the limit.
        val left = if (nearest != stepStart) 1.0 else 1 - (limit - stepStart) * step.rate / v0
        val state = springState(stepStart + v0 / step.rate * (1 - left) - limit, v0 * left, RUBBER_BAND, max(0.0, elapsed + ln(left) / step.rate))
        value = if (state.settled) limit else limit + state.offset
        velocity = if (state.settled) 0.0 else state.velocity
        return if (state.settled) 0.0 else null
    }

    private fun startRound() {
        index = 0

        if (!motion.reverse) {
            value = start
            velocity = 0.0
            return
        }

        backwards = !backwards
        steps = if (backwards) reversedSteps() else motion.steps
    }

    /** The same steps from the last to the first, each back to where it began. */
    private fun reversedSteps(): List<SharedValueMotion.Step> {
        var point = start
        return motion.steps.map { step ->
            step.headingFor(point).also { point = step.target ?: point }
        }.asReversed()
    }

    private companion object {
        /**
         * Steps one [advance] may finish. A slow frame can cover many short
         * ones, and time over this is dropped rather than caught up with.
         */
        const val STEPS_PER_ADVANCE = 1024

        /** Brings a value back to a limit, without swinging past it. */
        val RUBBER_BAND = SharedValueMotion.Step.Spring(0.0, stiffness = 120.0, damping = 22.0, mass = 1.0, velocity = null)
    }
}

private class SpringState(val offset: Double, val velocity: Double, val settled: Boolean)

/** A damped spring, solved rather than stepped, so it is the same at any frame rate. */
private fun springState(x0: Double, v0: Double, spring: SharedValueMotion.Step.Spring, t: Double): SpringState {
    val a = spring.damping / (2 * spring.mass)
    val w = sqrt(spring.stiffness / spring.mass)
    val x: Double
    val v: Double

    if (abs(a - w) < w * 1e-6) {
        val c = v0 + a * x0
        val e = exp(-a * t)
        x = e * (x0 + c * t)
        v = e * (c - a * (x0 + c * t))
    } else if (a < w) {
        val b = sqrt(w * w - a * a)
        val c = (v0 + a * x0) / b
        val e = exp(-a * t)
        x = e * (x0 * cos(b * t) + c * sin(b * t))
        v = -a * x + e * b * (c * cos(b * t) - x0 * sin(b * t))
    } else {
        val b = sqrt(a * a - w * w)
        val r1 = -a + b
        val r2 = -a - b
        val c1 = (v0 - r2 * x0) / (r1 - r2)
        val c2 = x0 - c1
        x = c1 * exp(r1 * t) + c2 * exp(r2 * t)
        v = c1 * r1 * exp(r1 * t) + c2 * r2 * exp(r2 * t)
    }

    // Done within a thousandth of the way it had to go, and slow enough not
    // to leave that again.
    val rest = max(abs(x0), abs(v0) / w) * 0.001
    return SpringState(x, v, abs(x) <= rest && abs(v) <= rest * w)
}

/** How a timing gets from start to end. */
internal sealed interface SharedValueEasing {
    /** [x] runs from 0 to 1. */
    fun value(x: Double): Double

    /** How fast [value] changes at [x], as a fraction of the whole way per whole duration. */
    fun slope(x: Double): Double {
        val step = 0.001
        val low = max(0.0, x - step)
        val high = min(1.0, low + step)
        return (value(high) - value(low)) / (high - low)
    }

    /** The control points of a cubic-bezier. */
    class Bezier(private val curve: DoubleArray) : SharedValueEasing {
        override fun value(x: Double) = CubicBezier.value(curve, x)
    }

    /** The curve's values at even distances, first to last. */
    class Table(private val table: DoubleArray) : SharedValueEasing {
        override fun value(x: Double): Double {
            val place = x.coerceIn(0.0, 1.0) * (table.size - 1)
            val index = min(place.toInt(), table.size - 2)
            return table[index] + (place - index) * (table[index + 1] - table[index])
        }
    }

    /** Jumps from one value to the next, so it has no speed to carry on with. */
    class Steps(private val table: DoubleArray) : SharedValueEasing {
        override fun value(x: Double) = if (x >= 1) 1.0 else table[max(0, (x * table.size).toInt())]
        override fun slope(x: Double) = 0.0
    }

    companion object {
        private const val MAX_ENTRIES = 512
        private val known = HashMap<String, SharedValueEasing>()

        /** The easing PHP wrote into a prop, null without one. Main thread only. */
        fun named(prop: String, props: GenericProps): SharedValueEasing? {
            val json = props.getString(prop, "")
            if (json.isEmpty()) return null
            known[json]?.let { return it }

            val easing = runCatching { JSONObject(json) }.getOrNull()?.let(::parse) ?: return null
            if (known.size >= 256) known.clear()
            known[json] = easing
            return easing
        }

        fun parse(raw: JSONObject): SharedValueEasing? {
            val table = raw.optJSONArray("table")
            val points = table ?: raw.optJSONArray("curve") ?: return null
            if (points.length() > MAX_ENTRIES) return null
            val numbers = DoubleArray(points.length()) { SharedValueMotion.number(points.opt(it)) ?: return null }

            return when {
                table == null -> Bezier(numbers).takeIf {
                    numbers.size == 4 && numbers[0] in 0.0..1.0 && numbers[2] in 0.0..1.0
                }
                raw.optBoolean("hold") -> Steps(numbers).takeIf { numbers.isNotEmpty() }
                else -> Table(numbers).takeIf { numbers.size >= 2 }
            }
        }
    }
}

/**
 * How fast something other than a motion, such as a finger, is moving a
 * value, from its writes. Times are in seconds.
 */
internal class SharedValueSpeed(private var value: Double, private var time: Double) {
    private var speed = 0.0

    fun movedTo(value: Double, time: Double) {
        val passed = time - this.time
        // A second write in the same instant, as when a finger lifts, says
        // nothing about the speed.
        if (passed < 0.002) {
            this.value = value
            return
        }
        val latest = (value - this.value) / passed
        speed = if (passed > MEMORY) 0.0 else if (speed == 0.0) latest else speed * 0.4 + latest * 0.6
        this.value = value
        this.time = time
    }

    /** Units per second. */
    fun current(time: Double): Double = if (time - this.time > MEMORY) 0.0 else speed

    private companion object {
        /**
         * Seconds without a write after which the value counts as still. Long
         * enough for PHP to answer a finger that lifted.
         */
        const val MEMORY = 0.12
    }
}

/** CSS `cubic-bezier()`: a curve is x1, y1, x2, y2. */
private object CubicBezier {
    fun value(curve: DoubleArray, x: Double): Double {
        if (x <= 0) return 0.0
        if (x >= 1) return 1.0
        return point(curve[1], curve[3], solve(curve, x))
    }

    /** x only ever rises along the curve, so halving always finds it. */
    private fun solve(curve: DoubleArray, x: Double): Double {
        var low = 0.0
        var high = 1.0
        repeat(30) {
            val middle = (low + high) / 2
            if (point(curve[0], curve[2], middle) < x) low = middle else high = middle
        }
        return (low + high) / 2
    }

    private fun point(p1: Double, p2: Double, t: Double): Double {
        val u = 1 - t
        return 3 * u * u * t * p1 + 3 * u * t * t * p2 + t * t * t
    }
}
