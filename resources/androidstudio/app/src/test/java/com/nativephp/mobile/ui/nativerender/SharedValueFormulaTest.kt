package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** The same references, with the same numbers, as SharedValueFormulaTests.swift. */
class SharedValueFormulaTest {
    private fun value(ref: String, vararg values: Pair<Int, Double>): Double? =
        SharedValueFormula.parse(ref)?.value { mapOf(*values)[it] ?: Double.NaN }?.takeIf { !it.isNaN() }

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
    fun goesOnPastTheStopsWhenToldTo() {
        val at = { side: String, v: Double -> value("__sv:1|interp:0,100,200:0,1,3$side", 1 to v)!! }
        assertEquals(listOf(-1.0, 2.0, 5.0), listOf(-100.0, 150.0, 300.0).map { at(":both", it) })
        assertEquals(listOf(0.0, 5.0), listOf(-100.0, 300.0).map { at(":above", it) })
        assertEquals(listOf(-1.0, 3.0), listOf(-100.0, 300.0).map { at(":below", it) })
        assertEquals(listOf(0.0, 3.0), listOf(-100.0, 300.0).map { at("", it) })
        assertNull(value("__sv:1|interp:0,1:0,1:sideways", 1 to 1.0))
        assertEquals(4.0, value("__sv:1|interp:1,1:4,5:both", 1 to 0.0)!!, 0.0)
    }

    @Test
    fun aNumberThatIsNotOneStaysSo() {
        assertEquals(0.0, value("__sv:1|sqrt|clamp:0,1|finite", 1 to -4.0)!!, 0.0)
        assertEquals(0.0, value("__sv:1|sqrt|max:5|finite", 1 to -4.0)!!, 0.0)
    }

    @Test
    fun worksItOutAgainWhenANumberChanges() {
        val formula = SharedValueFormula.parse("__sv:1:3|__sv:2:1|add")!!
        var second = Double.NaN
        val numbers = SharedValueFormula.Numbers { if (it == 2) second else Double.NaN }
        assertEquals(4.0, formula.value(numbers), 0.0)
        second = 10.0
        assertEquals(13.0, formula.value(numbers), 0.0)
        assertEquals(13.0, formula.value(numbers), 0.0)
        second = Double.NaN
        assertEquals(4.0, formula.value(numbers), 0.0)
    }

    /** Those of `SharedValueFunctionTest.php`, at -7.5 and 2. */
    @Test
    fun runsFunctions() {
        listOf(
            "__sv:1|let:0|gt:0|get:0|get:0|div:4|if|finite" to -1.875,
            "__sv:1:-7.5|lt:0|__sv:2:2|let:0|gte:3|not|and|get:0|eq:9|or|finite" to 1.0,
            "__sv:1:-7.5|let:0|__sv:2:2|let:1|lte|get:0|get:1|ne|mul:2|add|finite" to 3.0,
            "__sv:1|let:0|round|mul:1000|get:0|floor|mul:100|add|get:0|ceil|mul:10|add|get:0|trunc|add|finite" to -8877.0,
            "__sv:1:-7.5|__sv:2:2|let:0|mod|get:0|pow:3|add|get:0|under:2|pow|add|finite" to 10.5,
            "__sv:1:-7.5|let:0|sin|get:0|cos|add|__sv:2:2|let:1|tan|add|get:0|get:1|atan2|add|get:1|atan|add|finite" to -2.9794497394546973,
            "__sv:2|let:0|sqrt|get:0|exp|add|get:0|log|add|get:0|mul:-1|abs|add|get:0|div:4|let:1|asin|add|get:1|acos|add|finite" to 13.067213168658627,
            "__sv:1|sqrt|finite" to 0.0,
            "__sv:1|sqrt|trunc|gt:-1|finite" to 1.0,
            "__sv:2|let:0|sub:2|under:5|div|get:0|trunc|mod:0|add|finite" to 0.0,
        ).forEach { (ref, result) ->
            assertEquals(ref, result, value(ref, 1 to -7.5, 2 to 2.0)!!, 1e-12)
        }
    }

    @Test
    fun doesNotTurnAnAngleAroundAtRest() {
        assertEquals(0.0, value("__sv:1|let:0|get:0|atan2", 1 to -0.0)!!, 0.0)
    }

    @Test
    fun stopsAtAStepFromNewerPhpCode() {
        assertNull(value("__sv:1|teleport:3", 1 to 1.0))
        assertNull(SharedValueFormula.parse("__sv:1|let:5000"))
        assertNull(SharedValueFormula.parse("__sv:1|get:-1"))
    }

    @Test
    fun survivesWhatPhpWouldNotSend() {
        assertNull(SharedValueFormula.parse("12"))
        assertNull(SharedValueFormula.parse("__sv:x"))
        assertNull(value("__sv:1|add", 1 to 1.0))
        assertNull(value("__sv:1|if", 1 to 1.0))
        assertEquals(0.0, value("__sv:1|get:3", 1 to 1.0)!!, 0.0)
        assertEquals(1.0, value("__sv:1|interp:1:2|add:nan", 1 to 1.0)!!, 0.0)
        assertNull(value("__sv:1|mul:1e300|mul:1e300", 1 to 1.0))
    }

    @Test
    fun parsesEachReferenceOnceHoweverManyMoveTogether() {
        val cache = SharedValueFormulaCache(limit = 100)
        repeat(60) { for (id in 1..100) cache.formula("__sv:$id|mul:2") }
        assertEquals(100, cache.parsed)
    }

    @Test
    fun letsGoOfReferencesNobodyAsksForAnymore() {
        val cache = SharedValueFormulaCache(limit = 10)
        cache.formula("__sv:1")
        for (id in 2..40) cache.formula("__sv:$id")
        cache.formula("__sv:1")
        assertEquals(41, cache.parsed)
        assertNull(cache.formula("12"))
    }
}
