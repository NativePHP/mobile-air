package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Test

/** The same cases as SharedValueTiltTests.swift. */
class SharedValueTiltTest {
    @Test
    fun readsHowTheDeviceIsHeld() {
        val flat = SharedValueTilt.of(0.0, 0.0, 0)
        assertEquals(0.0, flat.x, 0.0)
        assertEquals(0.0, flat.y, 0.0)
        assertEquals(90.0, SharedValueTilt.of(0.0, 1.0, 0).y, 0.0)
        // Its left side is up, so it leans to the right.
        assertEquals(30.0, SharedValueTilt.of(-0.5, 0.0, 0).x, 0.0)
    }

    /** Upright in the reader's hands whichever way it is turned. */
    @Test
    fun followsTheScreen() {
        listOf(Triple(0, 0.0, 1.0), Triple(1, 1.0, 0.0), Triple(2, 0.0, -1.0), Triple(3, -1.0, 0.0))
            .forEach { (quarterTurns, upX, upY) ->
                val tilt = SharedValueTilt.of(upX, upY, quarterTurns)
                assertEquals(0.0, tilt.x, 0.0)
                assertEquals(90.0, tilt.y, 0.0)
            }
    }

    @Test
    fun staysInRangeOnANoisyReading() {
        assertEquals(90.0, SharedValueTilt.of(-1.02, 0.0, 0).x, 0.0)
    }
}
