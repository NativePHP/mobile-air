package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Test

class NodeOpacityTest {
    private val style = NodeStyle.EMPTY.copy(opacity = 0.5f)

    @Test
    fun darkOpacityZeroHidesTheNodeInTheDark() {
        assertEquals(0f, resolvedOpacity(style, GenericProps(mapOf("dark_opacity" to 0f)), isDarkMode = true), 0f)
    }

    @Test
    fun darkOpacityAppliesInTheDarkOnly() {
        val props = GenericProps(mapOf("dark_opacity" to 0.25f))

        assertEquals(0.25f, resolvedOpacity(style, props, isDarkMode = true), 0f)
        assertEquals(0.5f, resolvedOpacity(style, props, isDarkMode = false), 0f)
    }

    @Test
    fun aNodeWithoutDarkOpacityKeepsItsOwnInTheDark() {
        assertEquals(0.5f, resolvedOpacity(style, GenericProps(), isDarkMode = true), 0f)
        assertEquals(1f, resolvedOpacity(null, GenericProps(), isDarkMode = true), 0f)
    }
}
