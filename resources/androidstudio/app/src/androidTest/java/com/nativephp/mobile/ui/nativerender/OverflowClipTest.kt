package com.nativephp.mobile.ui.nativerender

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.width
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.getBoundsInRoot
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.width
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test

class OverflowClipTest {
    @get:Rule
    val composeRule = createComposeRule()

    @Test
    fun aChildThatOverhangsAnOverflowHiddenBoxIsCutAtItsEdge() {
        show(overflow = 1)

        assertEquals(20f, composeRule.onNodeWithTag("overhang").getBoundsInRoot().width.value, 0.5f)
    }

    @Test
    fun aChildThatOverhangsAPlainBoxShowsPastItsEdge() {
        show(overflow = 0)

        assertEquals(60f, composeRule.onNodeWithTag("overhang").getBoundsInRoot().width.value, 0.5f)
    }

    /**
     * A box 100 wide holding a child 60 wide at `absolute -right-[40]`, so
     * the child spans 80 to 140 and the last 40 of it lies past the box.
     */
    private fun show(overflow: Int) {
        val overhang = NativeUINode(
            id = 2,
            type = "column",
            layout = NodeLayout.EMPTY.copy(
                width = 60f, widthMode = SizeMode.FIXED, height = 20f, heightMode = SizeMode.FIXED,
                positionType = PositionType.ABSOLUTE, positionRight = -40f,
            ),
            style = null,
            props = GenericProps(mapOf("ref" to "overhang")),
            onPress = 0,
            onLongPress = 0,
            children = emptyList(),
        )
        val box = NativeUINode(
            id = 1,
            type = "column",
            layout = NodeLayout.EMPTY.copy(
                width = 100f, widthMode = SizeMode.FIXED, height = 40f, heightMode = SizeMode.FIXED, overflow = overflow,
            ),
            style = null,
            props = GenericProps(),
            onPress = 0,
            onLongPress = 0,
            children = listOf(overhang),
        )

        composeRule.setContent {
            Box(Modifier.width(300.dp)) { NodeView(box) }
        }
    }
}
