package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Test

class ScrolledLinesTest {
    @Test
    fun addsUpTheLinesThatWereOnScreen() {
        val lines = ScrolledLines()
        lines.measured(0, 100)
        lines.measured(1, 40)
        lines.measured(2, 60)

        assertEquals(0f, lines.before(0, spacing = 10))
        assertEquals(110f, lines.before(1, spacing = 10))
        assertEquals(160f, lines.before(2, spacing = 10))
    }

    @Test
    fun takesTheLastSizeOfALine() {
        val lines = ScrolledLines()
        lines.measured(0, 100)
        lines.measured(0, 30)

        assertEquals(30f, lines.before(1, spacing = 0))
    }

    @Test
    fun countsLinesItNeverSawAsAverage() {
        val lines = ScrolledLines()
        lines.measured(0, 100)
        lines.measured(9, 50)

        assertEquals(100f + 8 * 75f, lines.before(9, spacing = 0))
    }
}
