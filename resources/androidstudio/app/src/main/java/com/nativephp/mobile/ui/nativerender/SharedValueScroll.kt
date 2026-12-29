package com.nativephp.mobile.ui.nativerender

import androidx.compose.foundation.MutatePriority
import androidx.compose.foundation.gestures.Orientation
import androidx.compose.foundation.gestures.ScrollableState
import androidx.compose.foundation.interaction.DragInteraction
import androidx.compose.foundation.interaction.Interaction
import androidx.compose.foundation.interaction.InteractionSource
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.platform.LocalDensity
import kotlin.math.abs
import kotlinx.coroutines.launch

/**
 * Has the shared value an element binds with `scroll-x` or `scroll-y` follow
 * its scroll position, in points from the start of the content. It goes the
 * other way too: a motion PHP starts on the value scrolls the list along,
 * until it is done or a finger takes the list over.
 *
 * A lazy list only knows which row is at the top and how far that has moved,
 * so the rows before it are added up as they come by. After a jump over rows
 * that were never on screen, those count as the average row.
 *
 * iOS twin: `NativeRender/SharedValueScroll.swift`.
 */
@Composable
fun SharedValueScrollEffect(node: NativeUINode, state: LazyListState, horizontal: Boolean = false) {
    ScrollEffect(node, state, state.interactionSource, { horizontal }) { rows ->
        val info = state.layoutInfo
        info.visibleItemsInfo.forEach { rows.measured(it.index, it.size) }
        rows.before(state.firstVisibleItemIndex, info.mainAxisItemSpacing) + state.firstVisibleItemScrollOffset
    }
}

@Composable
fun SharedValueScrollEffect(node: NativeUINode, state: LazyGridState) {
    ScrollEffect(node, state, state.interactionSource, { state.layoutInfo.orientation == Orientation.Horizontal }) { lines ->
        val info = state.layoutInfo
        val horizontal = info.orientation == Orientation.Horizontal
        var first = 0
        info.visibleItemsInfo
            .groupBy { if (horizontal) it.column else it.row }
            .forEach { (line, items) ->
                lines.measured(line, items.maxOf { if (horizontal) it.size.width else it.size.height })
                if (items.any { it.index == state.firstVisibleItemIndex }) first = line
            }
        lines.before(first, info.mainAxisItemSpacing) + state.firstVisibleItemScrollOffset
    }
}

@Composable
private fun ScrollEffect(
    node: NativeUINode,
    state: ScrollableState,
    touches: InteractionSource,
    // Not read while composing: it is part of what changes as a grid scrolls.
    isHorizontal: () -> Boolean,
    position: (ScrolledLines) -> Float,
) {
    val x = node.props.getInt("scroll_x", 0)
    val y = node.props.getInt("scroll_y", 0)
    val density = LocalDensity.current.density
    val lines = remember(state) { ScrolledLines() }

    LaunchedEffect(state, x, y, density) {
        if (x <= 0 && y <= 0) return@LaunchedEffect
        // A grid knows which way it goes once it has been laid out.
        withFrameNanos {}
        val id = if (isHorizontal()) x else y
        if (id <= 0) return@LaunchedEffect

        /** Where a motion has put the list, in pixels. */
        var driven: Float? = null
        var isTouched = false
        fun publish() {
            driven = null
            SharedValueStore.set(id, position(lines) / density)
        }

        launch {
            snapshotFlow { position(lines) }.collect { at ->
                // If that is a motion's doing, the value is ahead already.
                if (driven?.let { abs(at - it) < 1 } != true) publish()
            }
        }
        launch {
            val held = HashSet<Interaction>()
            touches.interactions.collect {
                when (it) {
                    is DragInteraction.Start -> held += it
                    is DragInteraction.Stop -> held -= it.start
                    is DragInteraction.Cancel -> held -= it.start
                }
                // A motion that moves the list ends here.
                if (held.isNotEmpty() && !isTouched && driven != null) publish()
                isTouched = held.isNotEmpty()
            }
        }

        snapshotFlow { SharedValueStore.current(id) }.collect { value ->
            // The list's own scrolling, come back.
            if (value == null || abs(value * density - (driven ?: position(lines))) < 0.5f) return@collect
            if (isTouched) return@collect publish()
            // It may still be rolling on from a finger.
            if (state.isScrollInProgress) state.scroll(MutatePriority.UserInput) {}

            // More than once for a jump over rows that only now have a size.
            repeat(3) {
                val rest = value * density - position(lines)
                if (abs(rest) >= 0.5f) state.dispatchRawDelta(rest)
            }
            driven = position(lines)

            // There is no more to scroll, so the motion ends with it.
            if (if (value * density < position(lines)) !state.canScrollBackward else !state.canScrollForward) {
                if (abs(value * density - position(lines)) > density / 2) publish()
            }
        }
    }
}

/** The sizes of the lines of a lazy list that have been on screen. */
internal class ScrolledLines {
    private val sizes = HashMap<Int, Int>()
    private var total = 0L

    /** The line asked for last, and the measured ones before it: their size and number. */
    private var at = 0
    private var room = 0L
    private var known = 0

    fun measured(line: Int, size: Int) {
        val old = sizes.put(line, size)
        val more = size - (old ?: 0)
        total += more
        if (line < at) {
            room += more
            if (old == null) known++
        }
    }

    /** How much room the lines before [line] take, with [spacing] after each. */
    fun before(line: Int, spacing: Int): Float {
        // From where it was, as a list moves a line at a time.
        while (at < line) sizes[at++]?.let { room += it; known++ }
        while (at > line) sizes[--at]?.let { room -= it; known-- }

        if (line == 0 || sizes.isEmpty()) return 0f
        val average = total.toFloat() / sizes.size
        return room + (line - known) * average + line * spacing.toFloat()
    }
}
