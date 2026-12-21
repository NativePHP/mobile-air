package com.nativephp.mobile.ui.nativerender

import kotlin.math.abs
import kotlin.math.cos
import kotlin.math.exp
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
 */
internal class SharedValueMotion private constructor(
    val steps: List<Step>,
    val times: Int?,
    val reverse: Boolean,
    val wait: Double,
) {
    sealed interface Step {
        /** Null for a step that stays where it is. */
        val target: Double? get() = null
        val takesTime: Boolean

        fun headingFor(target: Double): Step = this

        /** Seconds, and the control points of a cubic-bezier. */
        class Timing(override val target: Double, val duration: Double, val curve: DoubleArray) : Step {
            override val takesTime get() = duration > 0
            override fun headingFor(target: Double) = Timing(target, duration, curve)
        }

        /** Without a velocity it carries on at the speed the value has. */
        class Spring(
            override val target: Double,
            val stiffness: Double,
            val damping: Double,
            val mass: Double,
            val velocity: Double?,
        ) : Step {
            override val takesTime get() = true
            override fun headingFor(target: Double) = Spring(target, stiffness, damping, mass, velocity)
        }

        class Wait(val duration: Double) : Step {
            override val takesTime get() = duration > 0
        }
    }

    /**
     * Where a phone with animations removed puts a value that starts at
     * [start]: where the motion ends, or where it is for one that never does.
     */
    fun restingPoint(start: Double): Double {
        val rounds = times ?: return start
        if (reverse && rounds % 2 == 0) return start
        return steps.lastOrNull { it.target != null }?.target ?: start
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

            return SharedValueMotion(
                steps = steps,
                times = times.takeIf { it != 0 },
                reverse = parameters["reverse"] as? Boolean ?: false,
                wait = wait / 1000,
            )
        }

        fun number(value: Any?): Double? = (value as? Number)?.toDouble()?.takeIf { it.isFinite() }

        private fun step(raw: JSONObject): Step? {
            when (raw.optString("kind")) {
                "timing" -> {
                    val to = number(raw.opt("to")) ?: return null
                    val ms = number(raw.opt("ms"))?.takeIf { it >= 0 } ?: return null
                    val points = raw.optJSONArray("curve")?.takeIf { it.length() == 4 } ?: return null
                    val curve = DoubleArray(4) { number(points.opt(it)) ?: return null }
                    if (curve[0] !in 0.0..1.0 || curve[2] !in 0.0..1.0) return null
                    return Step.Timing(to, ms / 1000, curve)
                }
                "spring" -> {
                    val to = number(raw.opt("to")) ?: return null
                    val stiffness = number(raw.opt("stiffness"))?.takeIf { it > 0 } ?: return null
                    val damping = number(raw.opt("damping"))?.takeIf { it > 0 } ?: return null
                    val mass = number(raw.opt("mass"))?.takeIf { it > 0 } ?: return null
                    return Step.Spring(to, stiffness, damping, mass, number(raw.opt("velocity")))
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
                    velocity = if (step.duration > 0) distance * CubicBezier.slope(step.curve, 1.0) / step.duration else 0.0
                    return elapsed - step.duration
                }
                val progress = elapsed / step.duration
                value = stepStart + distance * CubicBezier.value(step.curve, progress)
                velocity = distance * CubicBezier.slope(step.curve, progress) / step.duration
                return null
            }
            is SharedValueMotion.Step.Spring -> {
                val state = springState(stepStart - step.target, step.velocity ?: stepVelocity, step, elapsed)
                if (!state.settled) {
                    value = step.target + state.offset
                    velocity = state.velocity
                    return null
                }
                value = step.target
                velocity = 0.0
                return 0.0
            }
        }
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

/** CSS `cubic-bezier()`: a curve is x1, y1, x2, y2. */
private object CubicBezier {
    fun value(curve: DoubleArray, x: Double): Double {
        if (x <= 0) return 0.0
        if (x >= 1) return 1.0
        return point(curve[1], curve[3], solve(curve, x))
    }

    /** How fast [value] changes at [x], as a fraction of the whole way per whole duration. */
    fun slope(curve: DoubleArray, x: Double): Double {
        val step = 0.001
        val low = max(0.0, x - step)
        val high = min(1.0, low + step)
        return (value(curve, high) - value(curve, low)) / (high - low)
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
