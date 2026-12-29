package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertSame
import org.junit.Test

class FlexReverseTest {
    /** A column holding children 1, 2 and 3, with the given props and justify-content. */
    private fun line(props: Map<String, Any>, justify: Int = JustifyContent.START): NativeUINode {
        val layout = NodeLayout.EMPTY.copy(flexDirection = FlexDirection.ROW, justifyContent = justify)
        val generic = GenericProps(props)
        val children = (1..3).map { NativeUINode(it, "text", null, null, GenericProps(), 0, 0, emptyList()) }
        return NativeUINode(9, "column", layout, null, generic, 0, 0, children, NodeVariant.parse(generic, layout, null))
    }

    @Test
    fun aReversedLineDrawsItsChildrenFromTheEnd() {
        val resolved = line(mapOf("flex_reverse" to true)).resolved(390f)

        assertEquals(listOf(3, 2, 1), resolved.children.map { it.id })
        assertEquals(JustifyContent.END, resolved.layout?.justifyContent)
        assertEquals(FlexDirection.ROW, resolved.layout?.flexDirection)
    }

    @Test
    fun absoluteChildrenAndMenuItemsKeepTheirPlace() {
        val layout = NodeLayout.EMPTY.copy(positionType = PositionType.ABSOLUTE)
        fun absolute(id: Int) = NativeUINode(id, "text", layout, null, GenericProps(), 0, 0, emptyList())
        fun menuItem(id: Int) = NativeUINode(id, "top_bar_action", null, null, GenericProps(), 0, 0, emptyList())
        val node = line(mapOf("flex_reverse" to true))
        val children = listOf(absolute(4)) + node.children + listOf(menuItem(5), menuItem(6), absolute(7))

        assertEquals(listOf(4, 3, 2, 1, 5, 6, 7), node.copy(children = children).resolved(390f).children.map { it.id })
    }

    @Test
    fun justifyStartAndEndSwapWhileTheOthersStay() {
        fun justify(value: Int) = line(mapOf("flex_reverse" to true), value).resolved(390f).layout?.justifyContent

        assertEquals(JustifyContent.START, justify(JustifyContent.END))
        assertEquals(JustifyContent.CENTER, justify(JustifyContent.CENTER))
        assertEquals(JustifyContent.SPACE_BETWEEN, justify(JustifyContent.SPACE_BETWEEN))
    }

    @Test
    fun aReversedLineIsReversedOnceAndKeepsItsIdentity() {
        val node = line(mapOf("flex_reverse" to true))
        val resolved = node.resolved(390f)

        assertSame(resolved, node.resolved(390f))
        assertSame(resolved, resolved.resolved(390f))
        assertFalse(resolved.props.has("flex_reverse"))
    }

    @Test
    fun aPlainLineIsLeftAsItIs() {
        val node = line(emptyMap())

        assertSame(node, node.resolved(390f))
    }

    @Test
    fun aBreakpointReversesALine() {
        val node = line(mapOf("_variants" to """[{"min":768,"props":{"flex_reverse":true}}]"""))

        assertEquals(listOf(1, 2, 3), node.resolved(390f).children.map { it.id })
        assertEquals(listOf(3, 2, 1), node.resolved(800f).children.map { it.id })
    }

    @Test
    fun aBreakpointUndoesAReversedLine() {
        val node = line(mapOf("flex_reverse" to true, "_variants" to """[{"min":768,"props":{"flex_reverse":false}}]"""))

        assertEquals(listOf(3, 2, 1), node.resolved(390f).children.map { it.id })
        assertEquals(listOf(1, 2, 3), node.resolved(800f).children.map { it.id })
        assertEquals(JustifyContent.START, node.resolved(800f).layout?.justifyContent)
    }
}
