package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class SharedValueSourcesTest {
    @Test
    fun `gravity points down`() {
        // Upright, Android reports what holds the device up.
        assertArrayEquals(floatArrayOf(-0f, -9.81f, -0f), SensorReading.gravity(floatArrayOf(0f, 9.81f, 0f)), 0f)
    }

    @Test
    fun `turning is in degrees`() {
        assertArrayEquals(floatArrayOf(180f, -90f, 0f), SensorReading.turning(floatArrayOf(Math.PI.toFloat(), -Math.PI.toFloat() / 2, 0f)), 1e-3f)
    }

    @Test
    fun `it rounds, so that a device lying still draws nothing`() {
        assertArrayEquals(floatArrayOf(1.23f, -0.01f, 0f), SensorReading.rounded(floatArrayOf(1.2345f, -0.0051f, Float.NaN)), 0f)
    }

    @Test
    fun `a turn goes the short way around`() {
        assertEquals(-170f, SensorReading.halfTurns(190f), 0f)
        assertEquals(170f, SensorReading.halfTurns(-190f), 0f)
        assertEquals(20f, SensorReading.halfTurns(20f), 0f)
    }

    @Test
    fun `a value nothing reads is let go`() {
        val unread = Unread()
        unread.written(1000)
        unread.written(2900)
        assertFalse(unread.isAbandoned(3000))
        assertTrue(unread.isAbandoned(3001))

        unread.isRead()
        assertFalse(unread.isAbandoned(9000))
    }

    @Test
    fun `it leans like a tangent, and never lies flat`() {
        assertEquals(1f, lean(45f), 1e-5f)
        assertEquals(-1f, lean(-45f), 1e-5f)
        assertTrue(lean(90f).isFinite())
    }
}
