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
    }
}
