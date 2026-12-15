package com.nativephp.mobile.ui.nativerender

import androidx.compose.foundation.clickable
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * A stack level keeps its saved state (a list's scroll position, anything in
 * `rememberSaveable`) while another level is pushed over it, as iOS's
 * NavigationStack does.
 */
@RunWith(AndroidJUnit4::class)
class NativeRootStackLevelStateTest {
    @get:Rule
    val composeRule = createComposeRule()

    @Before
    fun setUp() {
        NavigationCoordinator.reset()
        // Counts its taps in saved state, the way a list keeps its position.
        NativeRendererRegistry.register("saved_counter") { _, modifier ->
            val taps = rememberSaveable { mutableIntStateOf(0) }
            Text("taps ${taps.intValue}", modifier.clickable { taps.intValue++ })
        }
    }

    @Test
    fun aCoveredLevelKeepsItsSavedState() {
        val root = mutableStateOf(stackNode(uri = "/people", depth = 1))
        composeRule.setContent {
            MaterialTheme {
                NativeRootStackRenderer(root.value)
            }
        }

        composeRule.onNodeWithText("taps 0").performClick()
        composeRule.onNodeWithText("taps 1").performClick()
        publish(root, stackNode(uri = "/people/teams", depth = 2))
        composeRule.onNodeWithText("taps 0").assertIsDisplayed()

        publish(root, stackNode(uri = "/people", depth = 1))
        composeRule.onNodeWithText("taps 2").assertIsDisplayed()
    }

    @Test
    fun aPoppedLevelStartsFreshWhenPushedAgain() {
        val root = mutableStateOf(stackNode(uri = "/people", depth = 1))
        composeRule.setContent {
            MaterialTheme {
                NativeRootStackRenderer(root.value)
            }
        }

        publish(root, stackNode(uri = "/people/teams", depth = 2))
        composeRule.onNodeWithText("taps 0").performClick()
        composeRule.onNodeWithText("taps 1").assertIsDisplayed()

        publish(root, stackNode(uri = "/people", depth = 1))
        publish(root, stackNode(uri = "/people/teams", depth = 2))
        composeRule.onNodeWithText("taps 0").assertIsDisplayed()
    }

    private fun publish(root: MutableState<NativeUINode>, node: NativeUINode) {
        composeRule.runOnIdle { root.value = node }
        composeRule.waitForIdle()
    }

    private fun stackNode(uri: String, depth: Int) = node(
        type = "native_root_stack",
        props = mapOf("title" to "People", "current_uri" to uri, "stack_depth" to depth),
        children = listOf(node(type = "saved_counter")),
    )

    private fun node(
        type: String,
        props: Map<String, Any> = emptyMap(),
        children: List<NativeUINode> = emptyList(),
    ) = NativeUINode(
        id = 1,
        type = type,
        layout = null,
        style = null,
        props = GenericProps(props),
        onPress = 0,
        onLongPress = 0,
        children = children,
    )
}
