package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class SharedValuePathTest {
    @Test
    fun `it reads the four commands`() {
        val path = SharedValuePath.parse("M10 10L20 -10.5C20 15 15 20 10 20Z")

        assertEquals("MLCZ", path.commands)
        assertEquals(listOf(10f, 10f, 20f, -10.5f, 20f, 15f, 15f, 20f, 10f, 20f), path.numbers.toList())
        assertEquals("", SharedValuePath.parse("").commands)
    }

    @Test
    fun `it turns one path into another`() {
        val stops = SharedValuePath.Stops.parse("0,1,3", "M0 0L10 0|M0 10L20 10|M0 0L0 0")!!

        assertEquals(SharedValuePath.parse("M0 0L10 0"), stops.path(-1.0))
        assertEquals(SharedValuePath.parse("M0 5L15 5"), stops.path(0.5))
        assertEquals(SharedValuePath.parse("M0 5L10 5"), stops.path(2.0))
        assertEquals(SharedValuePath.parse("M0 0L0 0"), stops.path(9.0))
    }

    @Test
    fun `it needs a path for every stop`() {
        assertNull(SharedValuePath.Stops.parse("0,1", "M0 0L1 1"))
        assertNull(SharedValuePath.Stops.parse("", ""))
    }
}
