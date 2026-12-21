package com.nativephp.mobile.ui.nativerender

import androidx.compose.foundation.gestures.Orientation
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.platform.LocalDensity

/**
 * Has the shared value an element binds with `scroll-x` or `scroll-y` follow
 * its scroll position, in points from the start of the content.
 *
 * A lazy list only knows which row is at the top and how far that has moved,
 * so the rows before it are added up as they come by. After a jump over rows
 * that were never on screen, those count as the average row.
 *
 * iOS twin: `NativeRender/SharedValueScroll.swift`.
 */
@Composable
fun SharedValueScrollEffect(node: NativeUINode, state: LazyListState, horizontal: Boolean = false) {
    ScrollEffect(node, state, horizontal) { rows ->
        val info = state.layoutInfo
        info.visibleItemsInfo.forEach { rows.measured(it.index, it.size) }
        rows.before(state.firstVisibleItemIndex, info.mainAxisItemSpacing) + state.firstVisibleItemScrollOffset
    }
}

@Composable
fun SharedValueScrollEffect(node: NativeUINode, state: LazyGridState) {
    ScrollEffect(node, state, state.layoutInfo.orientation == Orientation.Horizontal) { lines ->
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
private fun ScrollEffect(node: NativeUINode, state: Any, horizontal: Boolean, position: (ScrolledLines) -> Float) {
    val id = node.props.getInt(if (horizontal) "scroll_x" else "scroll_y", 0)
    val density = LocalDensity.current.density
    val lines = remember(state) { ScrolledLines() }

    LaunchedEffect(state, id, density) {
        if (id <= 0) return@LaunchedEffect
        snapshotFlow { position(lines) }.collect { SharedValueStore.set(id, it / density) }
    }
}

/** The sizes of the lines of a lazy list that have been on screen. */
internal class ScrolledLines {
    private val sizes = HashMap<Int, Int>()
    private var total = 0L

    fun measured(line: Int, size: Int) {
        total += size - (sizes.put(line, size) ?: 0)
    }

    /** How much room the lines before [line] take, with [spacing] after each. */
    fun before(line: Int, spacing: Int): Float {
        if (line == 0 || sizes.isEmpty()) return 0f
        val average = total.toFloat() / sizes.size
        var room = 0f
        for (i in 0 until line) room += sizes[i]?.toFloat() ?: average
        return room + line * spacing.toFloat()
    }
}
