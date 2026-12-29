package com.nativephp.mobile.ui.nativerender

import com.nativephp.mobile.ui.nativerender.NodePresence.Look
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The rows PHP writes in `Presence.php`, as in `NodePresenceTests.swift`. */
class NodePresenceTest {
    private fun presence(wire: String) = NodePresence.parse(wire)!!

    @Test
    fun `it goes from one look to the other`() {
        val presence = presence("opacity,translate-y;0,0,24;1,1,0")

        assertEquals(Look(opacity = 0f, translateY = 24f), presence.look(0f))
        assertEquals(Look(opacity = 0.25f, translateY = 18f), presence.look(0.25f))
        assertEquals(Look(), presence.look(1f))
    }

    @Test
    fun `it goes past the looks in between`() {
        val presence = presence("scale,shift-x;0,0,1;0.5,1.2,0;1,1,0")

        assertEquals(0.6f, presence.look(0.25f).scale, 1e-5f)
        assertEquals(0.5f, presence.look(0.25f).shiftX, 1e-5f)
        assertEquals(1.2f, presence.look(0.5f).scale, 1e-5f)
        assertEquals(1.1f, presence.look(0.75f).scale, 1e-5f)
    }

    /** Compose multiplies by 72 and calls that pixels. */
    @Test
    fun `a turn looks as deep on every screen`() {
        for (density in listOf(1f, 2.625f, 3.5f)) {
            assertEquals(250f * density, cameraDistance(250f, density) * 72, 1e-3f)
        }
        assertTrue(cameraDistance(0f, 2f) > 0f)
    }

    /** As a spring does. */
    @Test
    fun `it carries on past the end`() {
        val presence = presence("scale;0,0.5;1,1")
        assertEquals(1.1f, presence.look(1.2f).scale, 1e-5f)
        assertEquals(0.4f, presence.look(-0.2f).scale, 1e-5f)
    }

    @Test
    fun `it leaves out a part it does not know`() {
        assertEquals(Look(scale = 0f), presence("sparkle,scale;0,3,0;1,1,1").look(0f))
    }

    @Test
    fun `it knows whether it leans over`() {
        assertTrue(presence("skew-x;0,40;1,0").skews)
        assertTrue(!presence("rotate;0,40;1,0").skews)
    }

    @Test
    fun `it refuses what it cannot read`() {
        for (wire in listOf("", "fade", "scale;0,1", "scale;0,1;1", "scale;0,1;1,big")) assertNull(wire, NodePresence.parse(wire))
    }
}
