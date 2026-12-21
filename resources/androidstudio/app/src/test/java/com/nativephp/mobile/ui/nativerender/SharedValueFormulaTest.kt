package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** The same references, with the same numbers, as SharedValueFormulaTests.swift. */
class SharedValueFormulaTest {
    private fun value(ref: String, vararg values: Pair<Int, Double>): Double? =
        SharedValueFormula.parse(ref)?.value(mapOf(*values)::get)

    private fun color(ref: String, value: Double): Int? =
        SharedValueFormula.parse(ref)?.color { value }

    @Test
    fun runsAChainOfSteps() {
        assertEquals(7.0, value("__sv:1", 1 to 7.0)!!, 0.0)
        assertEquals(0.5, value("__sv:1|interp:0,100,200:0,1,0|clamp:0.25,1", 1 to 150.0)!!, 0.0)
        assertEquals(0.25, value("__sv:1|interp:0,100,200:0,1,0|clamp:0.25,1", 1 to 500.0)!!, 0.0)
        assertEquals(1.75, value("__sv:1|mul:2|sub:3|div:4", 1 to 5.0)!!, 0.0)
        assertEquals(10.0, value("__sv:1|min:10|max:4", 1 to 50.0)!!, 0.0)
    }

    @Test
    fun combinesValues() {
        assertEquals(7.0, value("__sv:1:10|__sv:2:5|mul:2|add", 1 to 1.0, 2 to 3.0)!!, 0.0)
        assertEquals(-20.0, value("__sv:1:10|__sv:2:5|sub|__sv:3:4|mul", 1 to 1.0, 2 to 3.0, 3 to 10.0)!!, 0.0)
        assertEquals(6.0, value("__sv:1:10|__sv:1:10|min", 1 to 6.0)!!, 0.0)
        assertEquals(0.0, value("__sv:1:10|__sv:2:0|div")!!, 0.0)
    }

    @Test
    fun fallsBackToTheNumberInTheReference() {
        assertEquals(11.0, value("__sv:1:10|__sv:2:5|add", 2 to 1.0)!!, 0.0)
        assertNull(value("__sv:1|add:5"))
    }

    @Test
    fun mixesColours() {
        val ref = "__sv:1|color:0,100,200:00000000,FFFF0000,FF0000FF"
        assertEquals(0, color(ref, -5.0))
        assertEquals(0x80FF0000.toInt(), color(ref, 50.0))
        assertEquals(0xFF800080.toInt(), color(ref, 150.0))
        assertEquals(0xFF0000FF.toInt(), color(ref, 900.0))
        assertNull(color("__sv:1", 1.0))
    }

    @Test
    fun survivesWhatPhpWouldNotSend() {
        assertNull(SharedValueFormula.parse("12"))
        assertNull(SharedValueFormula.parse("__sv:x"))
        assertNull(value("__sv:1|add", 1 to 1.0))
        assertEquals(1.0, value("__sv:1|teleport:3|interp:1:2|add:nan", 1 to 1.0)!!, 0.0)
        assertNull(value("__sv:1|mul:1e300|mul:1e300", 1 to 1.0))
    }
}
