package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Test

/** The same numbers as `SharedValueFormsTest.php` and `SharedValueTextTests.swift`. */
class SharedValueTextTest {
    @Test
    fun `it writes a number out`() {
        for ((number, text, expected) in listOf(
            Triple(41.6, SharedValueText(), "42"),
            Triple(2.5, SharedValueText(), "3"),
            Triple(-2.5, SharedValueText(), "-3"),
            Triple(-0.2, SharedValueText(), "0"),
            Triple(1_234_567.891, SharedValueText(decimals = 2, prefix = "$", separator = ","), "$1,234,567.89"),
            Triple(-1234.5, SharedValueText(decimals = 1, prefix = "$", separator = ","), "-$1,234.5"),
            Triple(999.0, SharedValueText(separator = ","), "999"),
            Triple(1000.0, SharedValueText(decimals = 2, suffix = " €", separator = ".", point = ","), "1.000,00 €"),
            Triple(0.05, SharedValueText(decimals = 1), "0.1"),
            Triple(3.0, SharedValueText(decimals = 3), "3.000"),
            Triple(1e30, SharedValueText(), "9000000000000000"),
            Triple(Double.NaN, SharedValueText(), ""),
        )) {
            assertEquals(expected, text.string(number))
        }
    }

    @Test
    fun `it writes seconds as a clock`() {
        for ((seconds, decimals, expected) in listOf(
            Triple(0.0, 0, "0:00"), Triple(59.99, 0, "0:59"), Triple(245.0, 0, "4:05"),
            Triple(3845.0, 0, "1:04:05"), Triple(65.255, 2, "1:05.25"), Triple(-65.0, 0, "-1:05"),
        )) {
            assertEquals(expected, SharedValueText(decimals = decimals, isTime = true).string(seconds))
        }
    }
}
