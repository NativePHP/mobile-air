package com.nativephp.mobile.ui.nativerender

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The same cases, with the same numbers, as SharedValueMotionTests.swift. */
class SharedValueMotionTest {
    private fun timing(to: Double, ms: Int, vararg curve: Double = doubleArrayOf(0.0, 0.0, 1.0, 1.0)) =
        JSONObject().put("kind", "timing").put("to", to).put("ms", ms).put("curve", JSONArray(curve.toList()))

    private fun spring(to: Double) =
        JSONObject().put("kind", "spring").put("to", to).put("stiffness", 200).put("damping", 20).put("mass", 1)

    private fun wait(ms: Int) = JSONObject().put("kind", "wait").put("ms", ms)

    private fun parse(vararg steps: JSONObject, times: Int = 1, reverse: Boolean = false, wait: Int = 0) =
        SharedValueMotion.parse(
            mapOf("steps" to JSONArray(steps.toList()), "times" to times, "reverse" to reverse, "wait" to wait),
        )

    private fun SharedValueMotion.valuesEvery(seconds: Double, count: Int): List<Double> {
        val run = SharedValueRun(this, 0.0)
        return List(count) { run.advance(seconds); run.value }
    }

    private fun assertValues(expected: List<Double>, actual: List<Double>) {
        assertEquals(expected.size, actual.size)
        expected.zip(actual).forEach { (want, got) -> assertEquals(want, got, 0.01) }
    }

    @Test
    fun easesAlongACubicBezier() {
        val motion = parse(timing(100.0, 500, 0.42, 0.0, 0.58, 1.0))!!

        assertValues(listOf(8.17, 33.19, 66.81, 91.83, 100.0), motion.valuesEvery(0.1, 5))
    }

    @Test
    fun carriesLeftOverTimeIntoTheNextStep() {
        val motion = parse(wait(100), timing(100.0, 200), timing(0.0, 100))!!

        // 180 ms is 80 into the first timing, 360 ms is 60 into the second.
        assertValues(listOf(40.0, 40.0, 0.0), motion.valuesEvery(0.18, 3))
    }

    @Test
    fun playsEveryOtherRoundBackwards() {
        val motion = parse(timing(100.0, 100), timing(50.0, 100), times = 2, reverse = true)!!

        assertValues(listOf(50.0, 100.0, 75.0, 50.0, 75.0, 100.0, 50.0, 0.0), motion.valuesEvery(0.05, 8))
    }

    @Test
    fun springLandsOnTheSameValuesAtAnyFrameRate() {
        val at = { frames: Int -> parse(timing(-10.0, 50), spring(100.0))!!.valuesEvery(0.2 / frames, frames).last() }

        assertEquals(69.3295, at(6), 0.001)
        assertEquals(at(6), at(24), 1e-9)
    }

    @Test
    fun springEndsExactlyOnItsTarget() {
        val run = SharedValueRun(parse(spring(100.0))!!, 0.0)
        var frames = 0
        while (!run.advance(1.0 / 60) && frames < 600) frames++

        assertTrue(frames < 120)
        assertEquals(100.0, run.value, 0.0)
        assertEquals(0.0, run.velocity, 0.0)
    }

    @Test
    fun springCarriesOnAtTheSpeedItIsGiven() {
        val run = SharedValueRun(parse(spring(0.0))!!, 0.0, velocity = 500.0)
        run.advance(0.05)

        assertEquals(14.539, run.value, 0.001)
    }

    @Test
    fun manyShortRoundsInOneSlowFrameDoNotEndARepeat() {
        val steps = Array(63) { timing(it.toDouble(), 0) } + timing(1.0, 1)
        val run = SharedValueRun(parse(*steps, times = 0)!!, 0.0)

        assertFalse(run.advance(0.25))
    }

    @Test
    fun restsWhereItEndsOrStaysForOneThatNeverDoes() {
        assertEquals(1.0, parse(timing(1.0, 10), wait(5))!!.restingPoint(3.0), 0.0)
        assertEquals(3.0, parse(timing(1.0, 10), times = 2, reverse = true)!!.restingPoint(3.0), 0.0)
        assertEquals(3.0, parse(timing(1.0, 10), times = 0)!!.restingPoint(3.0), 0.0)
    }

    private fun decay() = JSONObject().put("kind", "decay").put("deceleration", 0.998)

    private fun table(vararg values: Double) =
        JSONObject().put("kind", "timing").put("to", 100).put("ms", 400).put("table", JSONArray(values.toList()))

    @Test
    fun playsATableOfTheCurve() {
        assertValues(listOf(75.0, 150.0, 125.0, 100.0), parse(table(0.0, 1.5, 1.0))!!.valuesEvery(0.1, 4))
    }

    @Test
    fun holdsTheStepsOfATable() {
        assertValues(listOf(0.0, 50.0, 50.0, 100.0), parse(table(0.0, 0.5).put("hold", true))!!.valuesEvery(0.1, 4))
    }

    @Test
    fun decaysToAStop() {
        val motion = parse(decay().put("velocity", 1000))!!
        assertValues(listOf(315.93, 432.04, 474.71), motion.valuesEvery(0.5, 3))

        val run = SharedValueRun(motion, 0.0)
        assertFalse(run.advance(3.0))
        assertTrue(run.advance(1.0))
        assertEquals(499.4998, run.value, 0.001)
        assertEquals(run.value, motion.restingPoint(0.0), 0.0)
    }

    @Test
    fun decayStopsAtItsLimit() {
        val run = SharedValueRun(parse(decay().put("max", 300))!!, 0.0, velocity = 1000.0)

        assertFalse(run.advance(0.4))
        assertTrue(run.advance(0.2))
        assertEquals(300.0, run.value, 0.0)
        assertEquals(0.0, run.velocity, 0.0)
    }

    @Test
    fun decaySpringsBackFromItsLimit() {
        val motion = parse(decay().put("max", 300).put("velocity", 1000).put("rubberBand", true))!!
        // Past the limit 0.458 s in, and back on it at rest.
        assertValues(listOf(275.24, 311.95, 301.42), motion.valuesEvery(0.4, 1) + motion.valuesEvery(0.6, 1) + motion.valuesEvery(0.9, 1))

        val run = SharedValueRun(motion, 0.0)
        assertTrue(run.advance(3.0))
        assertEquals(300.0, run.value, 0.0)
        assertEquals(300.0, motion.restingPoint(0.0), 0.0)
    }

    @Test
    fun decaySpringsBackFromWhereItIsPastALimit() {
        val run = SharedValueRun(parse(decay().put("min", 0).put("rubberBand", true))!!, -50.0)
        assertFalse(run.advance(0.0))
        assertEquals(-50.0, run.value, 0.0)
        assertFalse(run.advance(0.1))
        assertTrue(run.value > -50 && run.value < 0)
        assertTrue(run.advance(3.0))
        assertEquals(0.0, run.value, 0.0)
    }

    @Test
    fun springEndsAtItsTargetWithoutOvershoot() {
        val run = SharedValueRun(parse(spring(100.0).put("damping", 5).put("overshoot", false))!!, 0.0)
        var highest = 0.0
        var frames = 0
        while (!run.advance(1.0 / 60) && frames < 600) {
            highest = maxOf(highest, run.value)
            frames++
        }

        assertTrue(frames in 1..30)
        assertTrue(highest < 100)
        assertEquals(100.0, run.value, 0.0)
        assertEquals(0.0, run.velocity, 0.0)
    }

    @Test
    fun knowsAMotionThatPlaysWithoutAnimationsToo() {
        val steps = "steps" to JSONArray(listOf(timing(1.0, 5)))
        assertTrue(SharedValueMotion.parse(mapOf(steps, "essential" to true))!!.essential)
        assertFalse(SharedValueMotion.parse(mapOf(steps))!!.essential)
    }

    @Test
    fun aValueAtRestHasNothingToDecay() {
        val run = SharedValueRun(parse(decay())!!, 7.0)

        assertTrue(run.advance(0.0))
        assertEquals(7.0, run.value, 0.0)
    }

    @Test
    fun knowsHowFastAFingerMovesAValue() {
        val speed = SharedValueSpeed(0.0, 10.0)
        for (frame in 1..5) speed.movedTo(frame * 10.0, 10 + frame * 0.01)
        speed.movedTo(50.0, 10.0505)

        assertEquals(1000.0, speed.current(10.08), 0.001)
        assertEquals(0.0, speed.current(10.3), 0.0)
    }

    @Test
    fun refusesWhatPhpWouldNotSend() {
        assertNull(SharedValueMotion.parse(emptyMap()))
        assertNull(parse())
        assertNull(parse(JSONObject().put("kind", "teleport")))
        assertNull(parse(timing(1.0, 0), times = 0))
        assertNull(parse(timing(1.0, -5)))
        assertNull(parse(timing(1.0, 5, 0.0, 0.0, 1.0)))
        assertNull(parse(spring(1.0).put("damping", 0)))
        assertNull(parse(*Array(65) { timing(1.0, 5) }))
        assertNull(parse(table(1.0)))
        assertNull(parse(table(*DoubleArray(513))))
        assertNull(parse(decay().put("deceleration", 1)))
        assertNull(parse(decay().put("min", 2).put("max", 1)))
        assertNull(parse(decay(), times = 2, reverse = true))
    }
}
