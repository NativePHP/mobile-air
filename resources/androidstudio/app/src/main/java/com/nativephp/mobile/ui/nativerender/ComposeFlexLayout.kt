package com.nativephp.mobile.ui.nativerender

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.FiniteAnimationSpec
import androidx.compose.animation.core.AnimationVector2D
import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.VectorConverter
import androidx.compose.animation.core.VisibilityThreshold
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.layout.positionInParent
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.round
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import androidx.compose.ui.Alignment
import androidx.compose.ui.BiasAlignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.layout.Measurable
import androidx.compose.ui.layout.MeasurePolicy
import androidx.compose.ui.layout.MeasureResult
import androidx.compose.ui.layout.MeasureScope
import androidx.compose.ui.layout.Placeable
import androidx.compose.ui.layout.layoutId
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt
import kotlin.math.sign

// MARK: - Flex Enums (match PHP/binary protocol values)

object FlexDirection {
    const val COLUMN = 0
    const val ROW = 1
}

object JustifyContent {
    const val START = 0
    const val CENTER = 1
    const val END = 2
    const val SPACE_BETWEEN = 3
    const val SPACE_AROUND = 4
    const val SPACE_EVENLY = 5
}

/**
 * local patch: true while the enclosing container's width is
 * definite — it fills, grows or is sized — i.e. the CSS situation in which
 * `align-items: stretch` (iOS's FlexContainer default) hands a column child
 * the container's width. Under a CONTENT-SIZED row child (a chip's pressable
 * in a flex-wrap row) Compose's fillMaxWidth would take the width available
 * to that child rather than its content width, so no stretching happens
 * there.
 */
val LocalDefiniteWidth = compositionLocalOf { true }

/** local patch: does this column child take the column's width, as on iOS? */
internal fun columnChildStretches(node: NativeUINode, align: Int): Boolean {
    val layout = node.layout
    val effectiveAlign = if ((layout?.alignSelf ?: 0) > 0) layout!!.alignSelf else align
    if (effectiveAlign == AlignItems.START || effectiveAlign == AlignItems.CENTER || effectiveAlign == AlignItems.END) return false
    if (layout != null && (layout.widthMode == SizeMode.FIXED || layout.widthMode == SizeMode.PERCENT) && layout.width > 0f) return false
    if (layout?.widthMode == SizeMode.FILL || effectiveAlign == AlignItems.STRETCH) return true
    return when (node.type) {
        // Centred / right-aligned text needs the width for the alignment to
        // mean anything; left text is identical filled or content-sized.
        "text" -> node.props.getInt("text_align").let { it == 1 || it == 2 }
        // Containers stretch unless they opt out with an explicit `self-start`.
        "row", "column", "pressable" -> (layout?.alignSelf ?: AlignItems.UNSET) != AlignItems.START
        else -> false
    }
}

/** local patch: a row child's width is definite when it grows, fills or is sized. */
internal fun rowChildDefinite(node: NativeUINode): Boolean {
    val layout = node.layout ?: return false
    return layout.flexGrow > 0f ||
        layout.widthMode == SizeMode.FILL ||
        ((layout.widthMode == SizeMode.FIXED || layout.widthMode == SizeMode.PERCENT) && layout.width > 0f) ||
        flexBasisMainSize(node, isRow = true) != null
}

/**
 * The main-axis size a child's `flex_basis` gives it, in dp, or null when
 * the basis leaves the existing sizing alone. Mirrors FlexContainer.swift's
 * hypothetical main size: an explicit basis wins, else a growing child
 * starts from 0, else it takes its content size.
 *
 *  - No basis (mode unset): null, so nothing changes for nodes that send none.
 *  - flex-grow > 0, or main-axis FILL (which iOS promotes to grow 1): null.
 *    These children get `Modifier.weight()`, which hands out the room left
 *    after the unweighted siblings, i.e. growth from a basis of 0. That is
 *    exactly Tailwind's `flex-1` (grow 1, shrink 1, basis 0). A grown child
 *    with a basis above 0 also gets only its weighted share; iOS adds the
 *    basis to the share, and the two agree only when bases are proportional
 *    to the grow factors.
 *  - Basis 0 without growth: null. iOS then takes the measured content size
 *    anyway (its re-measure keeps the larger value), as Android already does.
 *  - An explicit main-axis size (`w-*` in a row, `h-*` in a column, or a
 *    percent): null, so the authored size still decides what is drawn.
 *  - Otherwise the basis: a row child is that wide (text wraps to it, as
 *    iOS proposes that width), and a column child is at least that tall
 *    (iOS keeps the larger of the basis and the content height).
 */
internal fun flexBasisMainSize(node: NativeUINode, isRow: Boolean): Float? {
    val layout = node.layout ?: return null
    if (layout.flexBasisMode != FlexBasisMode.SET || layout.flexBasis <= 0f) return null
    if (layout.flexGrow > 0f) return null
    val mainMode = if (isRow) layout.widthMode else layout.heightMode
    val mainSize = if (isRow) layout.width else layout.height
    if (mainMode == SizeMode.FILL) return null
    if ((mainMode == SizeMode.FIXED || mainMode == SizeMode.PERCENT) && mainSize > 0f) return null
    return layout.flexBasis
}

object AlignItems {
    /**
     * No `items-*` / `self-*` class was authored — PHP omits `align_items`
     * entirely, so it arrives as 0 and each renderer applies its own default.
     * On Android that default is content-sizing (this file never adds
     * `fillMaxWidth()` for it), which is unchanged by #309.
     */
    const val UNSET = 0
    const val CENTER = 1
    const val END = 2
    const val STRETCH = 3

    /**
     * Explicitly authored `items-start` / `self-start`. Deliberately NOT 0:
     * while Android renders START and UNSET identically, iOS does not, and a
     * shared wire value meant iOS could not fix `items-start` without also
     * flipping every unclassed container (mobile-air #309). Android behaviour
     * is untouched — 4 falls through the same `else` branches 0 always did.
     */
    const val START = 4
}

object PositionType {
    const val RELATIVE = 0
    const val ABSOLUTE = 1
}

object Overflow {
    const val VISIBLE = 0
    const val HIDDEN = 1
    const val SCROLL = 2
}

object Display {
    const val FLEX = 0
    const val NONE = 1
}

/**
 * Renders children in a flex container using Compose's built-in Column/Row.
 * Maps flexbox properties to Compose equivalents:
 *   - flex_direction → Column or Row
 *   - justify_content → Arrangement
 *   - align_items → Alignment
 *   - flex_grow → Modifier.weight()
 *   - flex_basis → width (row) / min height (column), see flexBasisMainSize
 *   - gap → Arrangement.spacedBy()
 *   - FILL width/height → fillMaxWidth/fillMaxHeight
 *   - FIXED width/height → width/height
 *   - absolute positioning → Box overlay
 */
@Composable
fun FlexContainer(
    direction: Int = FlexDirection.COLUMN,
    justify: Int = JustifyContent.START,
    align: Int = AlignItems.STRETCH,
    gap: Float = 0f,
    wrap: Int = 0,
    childNodes: List<NativeUINode>,
    modifier: Modifier = Modifier,
    content: @Composable () -> Unit
) {
    // Separate absolute children from flow children
    val hasAbsolute = childNodes.any { (it.layout?.positionType ?: 0) == PositionType.ABSOLUTE }

    if (hasAbsolute) {
        // The flow block must size NORMALLY (never `matchParentSize()`) so
        // it can DETERMINE the Box's size when nothing else constrains it —
        // matching the Box to the flow content, not to the (typically tiny)
        // absolute child. The flip side: when the Box IS externally sized
        // (weight, fillMax), the content-sized flow block needs placing, and
        // the container's own justify/align decide where it sits — CSS lays
        // flow children out in the container's full box. Without this,
        // `items-center justify-center` silently top-start-pinned the flow
        // content on any container that also had absolute children.
        Box(
            modifier = modifier,
            contentAlignment = flowContentAlignment(direction, justify, align)
        ) {
            if (direction == FlexDirection.ROW) {
                FlexRow(justify, align, gap, wrap, childNodes, Modifier, content)
            } else {
                FlexColumn(justify, align, gap, childNodes, Modifier, content)
            }
            // Overlay absolute children on the container's real bounds.
            // CSS semantics, mirroring iOS `FlexContainer.placeAbsolute`:
            // one edge set anchors to it; BOTH opposing edges set stretch
            // the child between them (`inset-0` fills the container,
            // `inset-x-0` is full-bleed width); neither set falls back to
            // the top/leading origin. +0.0 means unset, any non-zero value
            // anchors (negatives overhang — the `-right-8` Tailwind bleed),
            // and IEEE -0.0 is an authored explicit zero (`bottom-0`).
            //
            // `matchParentSize()` hands each child the container's exact
            // bounds without letting it influence them — absolute children
            // never size the container (parity with iOS).
            childNodes.forEach { node ->
                // Skipped like hidden flow children. Composed, a hidden
                // absolute child still drew its `bg-*` at its fixed size,
                // because nodeLayout's size(0) / alpha(0) sit inside nodeStyle.
                if ((node.layout?.display ?: 0) == Display.NONE) return@forEach
                if ((node.layout?.positionType ?: 0) == PositionType.ABSOLUTE) {
                    key(node.id, node.type) {
                        AbsolutePositionedChild(node = node, modifier = Modifier.matchParentSize())
                    }
                }
            }
        }
    } else {
        if (direction == FlexDirection.ROW) {
            FlexRow(justify, align, gap, wrap, childNodes, modifier, content)
        } else {
            FlexColumn(justify, align, gap, childNodes, modifier, content)
        }
    }
}

/**
 * Placement of the content-sized flow block inside a Box that also hosts
 * absolute children. space-between/around/evenly need the full main axis to
 * mean anything for a content-sized block, so they fall back to start.
 */
private fun flowContentAlignment(direction: Int, justify: Int, align: Int): Alignment {
    fun mainBias(j: Int): Float = when (j) {
        JustifyContent.CENTER -> 0f
        JustifyContent.END -> 1f
        else -> -1f
    }
    fun crossBias(a: Int): Float = when (a) {
        AlignItems.CENTER -> 0f
        AlignItems.END -> 1f
        else -> -1f
    }
    return if (direction == FlexDirection.ROW) {
        BiasAlignment(mainBias(justify), crossBias(align))
    } else {
        BiasAlignment(crossBias(align), mainBias(justify))
    }
}

/**
 * Measures and places one absolute child against the container bounds the
 * `matchParentSize` modifier hands us. A stretched axis (both opposing
 * insets set) is measured TIGHT — `absolute inset-x-0 justify-center` must
 * make the child the container's full width so its own arrangement can
 * center content, exactly like iOS proposes the stretched size. Unset axes
 * measure within the bounds and anchor to whichever edge was authored.
 */
@Composable
private fun AbsolutePositionedChild(node: NativeUINode, modifier: Modifier) {
    val l = node.layout
    val left = l?.positionLeft ?: 0f
    val top = l?.positionTop ?: 0f
    val right = l?.positionRight ?: 0f
    val bottom = l?.positionBottom ?: 0f
    // -0.0f == 0f in Kotlin, so authored zeros need the raw sign bit.
    fun isSet(v: Float) = v != 0f || v.toRawBits() != 0
    val hasLeft = isSet(left)
    val hasTop = isSet(top)
    val hasRight = isSet(right)
    val hasBottom = isSet(bottom)

    Layout(content = { NodeView(node = node) }, modifier = modifier) { measurables, constraints ->
        val boundsW = constraints.maxWidth
        val boundsH = constraints.maxHeight
        val leftPx = left.dp.roundToPx()
        val topPx = top.dp.roundToPx()
        val rightPx = right.dp.roundToPx()
        val bottomPx = bottom.dp.roundToPx()
        val stretchW = if (hasLeft && hasRight) (boundsW - leftPx - rightPx).coerceAtLeast(0) else null
        val stretchH = if (hasTop && hasBottom) (boundsH - topPx - bottomPx).coerceAtLeast(0) else null
        // A `w-[700]` keeps its size in a smaller container and hangs over the
        // edge, as in CSS and on iOS. Without a size of its own a child still
        // measures within the container.
        val fixedW = if (l?.widthMode == SizeMode.FIXED) l.width.dp.roundToPx() else 0
        val fixedH = if (l?.heightMode == SizeMode.FIXED) l.height.dp.roundToPx() else 0
        val childConstraints = Constraints(
            minWidth = stretchW ?: 0,
            maxWidth = stretchW ?: max(boundsW, fixedW),
            minHeight = stretchH ?: 0,
            maxHeight = stretchH ?: max(boundsH, fixedH)
        )
        // A NodeView normally emits exactly one measurable, but a renderer
        // can legitimately emit none (display:none) — don't assume.
        val placeables = measurables.map { it.measure(childConstraints) }
        layout(boundsW, boundsH) {
            placeables.forEach { placeable ->
                val x = when {
                    hasLeft -> leftPx
                    hasRight -> boundsW - placeable.width - rightPx
                    else -> 0
                }
                val y = when {
                    hasTop -> topPx
                    hasBottom -> boundsH - placeable.height - bottomPx
                    else -> 0
                }
                placeable.place(x, y)
            }
        }
    }
}

@Composable
private fun FlexColumn(
    justify: Int,
    align: Int,
    gap: Float,
    childNodes: List<NativeUINode>,
    modifier: Modifier,
    content: @Composable () -> Unit
) {
    val arrangement = when (justify) {
        JustifyContent.CENTER -> if (gap > 0f) Arrangement.spacedBy(gap.dp, Alignment.CenterVertically) else Arrangement.Center
        JustifyContent.END -> if (gap > 0f) Arrangement.spacedBy(gap.dp, Alignment.Bottom) else Arrangement.Bottom
        JustifyContent.SPACE_BETWEEN -> Arrangement.SpaceBetween
        JustifyContent.SPACE_AROUND -> Arrangement.SpaceAround
        JustifyContent.SPACE_EVENLY -> Arrangement.SpaceEvenly
        else -> if (gap > 0f) Arrangement.spacedBy(gap.dp) else Arrangement.Top
    }

    val alignment = when (align) {
        AlignItems.CENTER -> Alignment.CenterHorizontally
        AlignItems.END -> Alignment.End
        else -> Alignment.Start // UNSET, START and STRETCH all start-align; STRETCH fills per-child
    }

    val animation = if (LocalAnimateLayoutChildren.current) rememberLayoutAnimation(childNodes) else null

    Column(
        modifier = modifier,
        verticalArrangement = arrangement,
        horizontalAlignment = alignment
    ) {
        childNodes.forEachIndexed { i, node ->
            if ((node.layout?.display ?: 0) == Display.NONE) return@forEachIndexed
            if ((node.layout?.positionType ?: 0) == PositionType.ABSOLUTE) return@forEachIndexed

            val childMod = buildChildModifier(node, isRow = false, align = align, scope = this)
            // a child that takes this column's width has
            // a definite width of its own only if this column's is definite.
            val childDefinite = (LocalDefiniteWidth.current && columnChildStretches(node, align)) ||
                ((node.layout?.widthMode == SizeMode.FIXED || node.layout?.widthMode == SizeMode.PERCENT) && (node.layout?.width ?: 0f) > 0f)
            // Keyed here, among the siblings, so a node's state follows its id
            // when an earlier sibling comes or goes. NodeView's own key sits
            // inside this call, where Compose only matches by position.
            key(node.id, node.type) {
                AnimatedLayoutChild(node, animation) { animated ->
                    CompositionLocalProvider(LocalDefiniteWidth provides childDefinite) {
                        NodeView(node = node, overrideModifier = animated.then(childMod))
                    }
                }
            }
        }
    }
}

@Composable
private fun FlexRow(
    justify: Int,
    align: Int,
    gap: Float,
    wrap: Int,
    childNodes: List<NativeUINode>,
    modifier: Modifier,
    content: @Composable () -> Unit
) {
    val animation = if (LocalAnimateLayoutChildren.current) rememberLayoutAnimation(childNodes) else null

    val arrangement = when (justify) {
        JustifyContent.CENTER -> if (gap > 0f) Arrangement.spacedBy(gap.dp, Alignment.CenterHorizontally) else Arrangement.Center
        JustifyContent.END -> if (gap > 0f) Arrangement.spacedBy(gap.dp, Alignment.End) else Arrangement.End
        JustifyContent.SPACE_BETWEEN -> Arrangement.SpaceBetween
        JustifyContent.SPACE_AROUND -> Arrangement.SpaceAround
        JustifyContent.SPACE_EVENLY -> Arrangement.SpaceEvenly
        else -> if (gap > 0f) Arrangement.spacedBy(gap.dp) else Arrangement.Start
    }

    val alignment = when (align) {
        AlignItems.CENTER -> Alignment.CenterVertically
        AlignItems.END -> Alignment.Bottom
        else -> Alignment.Top
    }

    // flex-wrap: children flow onto additional lines instead of overflowing /
    // clipping off the row's edge (no-wrap = 0). The line gap mirrors the
    // item gap.
    if (wrap != 0) {
        FlowRow(
            modifier = modifier,
            horizontalArrangement = arrangement,
            verticalArrangement = if (gap > 0f) Arrangement.spacedBy(gap.dp) else Arrangement.Top
        ) {
            childNodes.forEach { node ->
                if ((node.layout?.display ?: 0) == Display.NONE) return@forEach
                if ((node.layout?.positionType ?: 0) == PositionType.ABSOLUTE) return@forEach
                val childMod = buildChildModifier(node, isRow = true, align = align, scope = this)
                // same definite-width gate for flex-wrap children —
                // the chips in a wrapping row are exactly the content-sized case.
                key(node.id, node.type) {
                    AnimatedLayoutChild(node, animation) { animated ->
                        CompositionLocalProvider(LocalDefiniteWidth provides rowChildDefinite(node)) {
                            NodeView(node = node, overrideModifier = animated.then(childMod))
                        }
                    }
                }
            }
        }
        return
    }

    val flowNodes = childNodes.filter {
        (it.layout?.display ?: 0) != Display.NONE && (it.layout?.positionType ?: 0) != PositionType.ABSOLUTE
    }

    // Once a row has needed KeptWidthsFirstRowPolicy it keeps it. Switching
    // back to Row composes every child from scratch, losing animations,
    // loaded images and text field focus, and a sibling that comes and goes
    // would do that on every change. The policy lays a row out exactly as Row
    // does whenever nothing has to be measured out of order.
    val keptWidthsFirst = remember { RowLayoutChoice() }
    if (rowMeasuresKeptWidthsFirst(flowNodes)) {
        keptWidthsFirst.isChosen = true
    }

    if (keptWidthsFirst.isChosen) {
        Layout(
            content = {
                flowNodes.forEach { node ->
                    // Outside a RowScope, buildChildModifier leaves out
                    // weight() and align(); the RowChildSpec carries them.
                    val childMod = buildChildModifier(node, isRow = true, align = align, scope = Unit)
                    key(node.id, node.type) {
                        AnimatedLayoutChild(node, animation) { animated ->
                            CompositionLocalProvider(LocalDefiniteWidth provides rowChildDefinite(node)) {
                                NodeView(node = node, overrideModifier = animated.then(Modifier.layoutId(rowChildSpec(node, alignment))).then(childMod))
                            }
                        }
                    }
                }
            },
            modifier = modifier,
            measurePolicy = remember(arrangement, alignment) { KeptWidthsFirstRowPolicy(arrangement, alignment) }
        )
        return
    }

    Row(
        modifier = modifier,
        horizontalArrangement = arrangement,
        verticalAlignment = alignment
    ) {
        flowNodes.forEach { node ->
            val childMod = buildChildModifier(node, isRow = true, align = align, scope = this)
            // a row child's width is definite only when it grows or is sized.
            key(node.id, node.type) {
                AnimatedLayoutChild(node, animation) { animated ->
                    CompositionLocalProvider(LocalDefiniteWidth provides rowChildDefinite(node)) {
                        NodeView(node = node, overrideModifier = animated.then(childMod))
                    }
                }
            }
        }
    }
}

private class RowLayoutChoice {
    var isChosen = false
}

// MARK: - Layout animation (`animate-layout`)

/**
 * True for the flex container of a node with `animate-layout`, provided by
 * `DefaultContainerNode` around its FlexContainer. Each animated child resets
 * it to false, so it never reaches the container's grandchildren. A local
 * rather than a parameter keeps FlexContainer's signature (and its
 * baseline-profile entry) as it was.
 */
val LocalAnimateLayoutChildren = staticCompositionLocalOf { false }

/** The props of that node, for its `layout-duration`, `-easing` and `-delay`. */
internal val LocalLayoutTiming = staticCompositionLocalOf<GenericProps?> { null }

/** How long after a change the children start to move. */
fun layoutDelay(props: GenericProps): Int = props.getFloat("layout_delay", 0f).toInt().coerceAtLeast(0)

/**
 * How a child of a container with `animate-layout` slides to its new place: a
 * spring close to iOS's, or what the container's `layout-duration` and
 * `layout-easing` ask for. For a list's `animateItem()` too.
 */
fun layoutPlacementSpec(props: GenericProps): FiniteAnimationSpec<IntOffset> {
    val easing = SharedValueEasing.named("layout_easing", props)
    return when {
        easing != null -> tween(
            durationMillis = props.getFloat("layout_duration", 300f).toInt().coerceAtLeast(0),
            delayMillis = layoutDelay(props),
            easing = easing.forCompose(),
        )
        else -> LayoutPlacementSpec
    }
}

/**
 * Motion state for the children of one container with `animate-layout`,
 * kept by node id and type rather than in each child's composition. The
 * container composes its children positionally, so a child that moves to
 * another place is composed afresh there; its motion has to outlive that to
 * slide from where it was.
 */
private class LayoutAnimationState(val scope: CoroutineScope) {
    /** Whether the container has been on screen for a frame, so a child it
     *  hasn't seen before is new and fades in. Not state: flipping it must
     *  not recompose the container. */
    var settled = false
    var timing: GenericProps? = null
    val children = HashMap<Pair<Int, String>, ChildMotion>()

    fun motion(node: NativeUINode): ChildMotion =
        children.getOrPut(node.id to node.type) { ChildMotion(appearing = settled && !node.props.has("enter")) }

    /** Forgets children that have gone and starts the fades of new ones. */
    fun afterFrame(childNodes: List<NativeUINode>) {
        settled = true
        val present = childNodes.mapTo(HashSet()) { it.id to it.type }
        children.keys.retainAll(present)
        for (motion in children.values) {
            if (motion.alpha.targetValue < 1f) {
                val delay = timing?.let(::layoutDelay) ?: 0
                scope.launch { motion.alpha.animateTo(1f, tween(durationMillis = 220, delayMillis = delay)) }
            }
        }
    }
}

private class ChildMotion(appearing: Boolean) {
    val alpha = Animatable(if (appearing) 0f else 1f)

    /** Where the container placed the child last, before the offset below. */
    val target = mutableStateOf<IntOffset?>(null)
    var placement: Animatable<IntOffset, AnimationVector2D>? = null

    /** Where it is on its way to, or about to be. */
    var heading: IntOffset? = null
}

@Composable
private fun rememberLayoutAnimation(childNodes: List<NativeUINode>): LayoutAnimationState {
    val scope = rememberCoroutineScope()
    val state = remember { LayoutAnimationState(scope) }
    state.timing = LocalLayoutTiming.current
    SideEffect { state.afterFrame(childNodes) }
    return state
}

/**
 * One child of a container with `animate-layout`. [animation] is null when
 * the container doesn't animate: the child is composed exactly as before.
 * When it animates, the child gets [layoutMotion] and its own children don't
 * inherit the container's `animate-layout`.
 */
@Composable
private fun AnimatedLayoutChild(
    node: NativeUINode,
    animation: LayoutAnimationState?,
    content: @Composable (Modifier) -> Unit,
) {
    if (animation == null) {
        content(Modifier)
        return
    }
    val animated = Modifier.layoutMotion(animation.motion(node), animation)
    CompositionLocalProvider(LocalAnimateLayoutChildren provides false) {
        content(animated)
    }
}

/** Spring for a child sliding to its new place, close to iOS's. */
private val LayoutPlacementSpec = spring(
    dampingRatio = Spring.DampingRatioNoBouncy,
    stiffness = Spring.StiffnessMediumLow,
    visibilityThreshold = IntOffset.VisibilityThreshold,
)

/**
 * Slides the child from where it was placed last frame to where it is placed
 * now, and fades it in when it's new. The Compose docs' "animate placement"
 * pattern: the offset is the difference between the animated position and
 * the real one, so layout itself is untouched.
 *
 * Runs on Compose's animation clock, which follows the system animator
 * duration scale; at 0 (animations off) the child lands at once.
 *
 * Removed children aren't faded out: a plain Column has nothing left to draw
 * once a child is gone. A lazy list's `animateItem()` does fade them.
 */
private fun Modifier.layoutMotion(motion: ChildMotion, animation: LayoutAnimationState): Modifier = this
    .onPlaced { motion.target.value = it.positionInParent().round() }
    .offset {
        val now = motion.target.value ?: return@offset IntOffset.Zero
        val anim = motion.placement
            ?: Animatable(now, IntOffset.VectorConverter).also { motion.placement = it }
        if ((motion.heading ?: anim.targetValue) != now) {
            motion.heading = now
            val timing = animation.timing
            animation.scope.launch {
                if (timing == null) return@launch run { anim.animateTo(now, LayoutPlacementSpec) }
                // The easing brings its own delay.
                if (!timing.has("layout_easing")) delay(layoutDelay(timing).toLong())
                anim.animateTo(now, layoutPlacementSpec(timing))
            }
        }
        anim.value - now
    }
    .graphicsLayer { alpha = motion.alpha.value }

/**
 * Does this row child keep its width when the row runs out of room?
 * `flex-shrink-0` says so, and so does a fixed `w-*`. Children that grow
 * are left out, because Row measures them last anyway.
 */
internal fun rowChildKeepsWidth(node: NativeUINode): Boolean {
    val layout = node.layout ?: return false
    if (rowChildWeight(node) > 0f) return false
    return layout.flexShrink == 0f || (layout.widthMode == SizeMode.FIXED && layout.width > 0f) ||
        flexBasisMainSize(node, isRow = true) != null
}

/** The Row weight `buildChildModifier` gives a row child: its flex-grow, or 1 for `w-full`. */
internal fun rowChildWeight(node: NativeUINode): Float {
    val layout = node.layout ?: return 0f
    return when {
        layout.flexGrow > 0f -> layout.flexGrow
        layout.widthMode == SizeMode.FILL -> 1f
        else -> 0f
    }
}

/**
 * Compose's Row measures its unweighted children in order, each with the
 * width the earlier ones left. Every child can shrink unless it says
 * otherwise (flex-shrink defaults to 1), so a long text ahead of a
 * `w-[98] flex-shrink-0` sibling takes the whole line and the sibling is
 * measured at zero width. iOS's FlexContainer shrinks the text instead.
 *
 * Only a row where a child that keeps its width comes after one that
 * shrinks needs measuring in another order. A row that never has one
 * keeps Compose's Row.
 */
internal fun rowMeasuresKeptWidthsFirst(flowNodes: List<NativeUINode>): Boolean {
    var sawShrinkingChild = false
    for (node in flowNodes) {
        if (rowChildWeight(node) > 0f) continue
        if (!rowChildKeepsWidth(node)) {
            sawShrinkingChild = true
        } else if (sawShrinkingChild) {
            return true
        }
    }
    return false
}

/** What [KeptWidthsFirstRowPolicy] needs to know about a child, carried as its layoutId. */
private data class RowChildSpec(
    val weight: Float,
    val keepsWidth: Boolean,
    val alignment: Alignment.Vertical
)

private fun rowChildSpec(node: NativeUINode, rowAlignment: Alignment.Vertical): RowChildSpec {
    val alignSelf = node.layout?.alignSelf ?: 0
    val alignment = when {
        alignSelf <= 0 || alignSelf == AlignItems.STRETCH -> rowAlignment
        alignSelf == AlignItems.CENTER -> Alignment.CenterVertically
        alignSelf == AlignItems.END -> Alignment.Bottom
        else -> Alignment.Top
    }
    return RowChildSpec(rowChildWeight(node), rowChildKeepsWidth(node), alignment)
}

/**
 * Compose's Row measuring, with one change: the unweighted children that
 * keep their width are measured first, and the ones that shrink share
 * whatever is left. Weights, gaps, arrangement and alignment follow
 * RowColumnMeasurePolicy line for line, so a row that fits lays out
 * exactly as Row would lay it out.
 *
 * Several shrinking children still take the room in order, as they do in
 * Row. iOS shrinks them in proportion to their content width, which needs
 * intrinsic measurements that not every renderer supports.
 */
private class KeptWidthsFirstRowPolicy(
    private val arrangement: Arrangement.Horizontal,
    private val rowAlignment: Alignment.Vertical
) : MeasurePolicy {
    override fun MeasureScope.measure(measurables: List<Measurable>, constraints: Constraints): MeasureResult {
        val mainMax = constraints.maxWidth
        val spacing = arrangement.spacing.roundToPx()
        val specs = measurables.map { it.layoutId as? RowChildSpec }
        val placeables = arrayOfNulls<Placeable>(measurables.size)

        var totalWeight = 0f
        var weightedCount = 0
        var fixedSpace = 0
        var crossSpace = 0
        var spaceAfterLastUnweighted = 0

        fun measureUnweighted(i: Int) {
            val remaining = mainMax - fixedSpace
            val placeable = measurables[i].measure(
                Constraints(
                    maxWidth = if (mainMax == Constraints.Infinity) Constraints.Infinity else remaining.coerceAtLeast(0),
                    maxHeight = constraints.maxHeight
                )
            )
            spaceAfterLastUnweighted = min(spacing, (remaining - placeable.width).coerceAtLeast(0))
            fixedSpace += placeable.width + spaceAfterLastUnweighted
            crossSpace = max(crossSpace, placeable.height)
            placeables[i] = placeable
        }

        measurables.indices.forEach { i ->
            val weight = specs[i]?.weight ?: 0f
            if (weight > 0f) {
                totalWeight += weight
                weightedCount++
            } else if (specs[i]?.keepsWidth == true) {
                measureUnweighted(i)
            }
        }
        measurables.indices.forEach { i ->
            if (placeables[i] == null && (specs[i]?.weight ?: 0f) <= 0f) measureUnweighted(i)
        }

        var weightedSpace = 0
        if (weightedCount == 0) {
            fixedSpace -= spaceAfterLastUnweighted
        } else {
            val targetSpace = if (mainMax != Constraints.Infinity) mainMax else constraints.minWidth
            val spacingTotal = spacing.toLong() * (weightedCount - 1)
            val remainingToTarget = (targetSpace - fixedSpace - spacingTotal).coerceAtLeast(0)
            val weightUnitSpace = remainingToTarget / totalWeight
            var remainder = remainingToTarget
            measurables.indices.forEach { i ->
                remainder -= (weightUnitSpace * (specs[i]?.weight ?: 0f)).roundToInt()
            }
            measurables.indices.forEach { i ->
                val weight = specs[i]?.weight ?: 0f
                if (weight <= 0f) return@forEach
                val remainderUnit = remainder.sign
                remainder -= remainderUnit
                val childWidth = max(0, (weightUnitSpace * weight).roundToInt() + remainderUnit)
                // Modifier.weight() fills its share, as `fill = true` does in Row.
                val placeable = measurables[i].measure(
                    Constraints.fitPrioritizingWidth(
                        minWidth = if (childWidth != Constraints.Infinity) childWidth else 0,
                        maxWidth = childWidth,
                        minHeight = 0,
                        maxHeight = constraints.maxHeight
                    )
                )
                weightedSpace += placeable.width
                crossSpace = max(crossSpace, placeable.height)
                placeables[i] = placeable
            }
            weightedSpace = (weightedSpace + spacingTotal).toInt().coerceIn(0, (mainMax - fixedSpace).coerceAtLeast(0))
        }

        val mainSize = max((fixedSpace + weightedSpace).coerceAtLeast(0), constraints.minWidth)
        val crossSize = max(crossSpace, constraints.minHeight)
        val widths = IntArray(measurables.size) { placeables[it]?.width ?: 0 }
        val positions = IntArray(measurables.size)
        with(arrangement) { arrange(mainSize, widths, layoutDirection, positions) }

        return layout(mainSize, crossSize) {
            placeables.forEachIndexed { i, placeable ->
                if (placeable == null) return@forEachIndexed
                val alignment = specs[i]?.alignment ?: rowAlignment
                placeable.place(positions[i], alignment.align(placeable.height, crossSize))
            }
        }
    }
}

/**
 * Apply `min_width` / `max_width` / `min_height` / `max_height` from the packed
 * node as Compose constraint bounds.
 *
 * A bound of 0 is "unset" on the wire, so it maps to [Dp.Unspecified] rather
 * than to a literal 0.dp — `widthIn(max = 0.dp)` would collapse the node.
 *
 * Shared by [buildChildModifier] and `NodeView`'s no-parent fallback so the
 * constraints apply whether or not the node sits inside a flex container.
 */
fun Modifier.applySizeConstraints(layout: NodeLayout?): Modifier {
    if (layout == null) return this

    var mod = this

    if (layout.minWidth > 0f || layout.maxWidth > 0f) {
        mod = mod.widthIn(
            min = if (layout.minWidth > 0f) layout.minWidth.dp else Dp.Unspecified,
            max = if (layout.maxWidth > 0f) layout.maxWidth.dp else Dp.Unspecified
        )
    }

    if (layout.minHeight > 0f || layout.maxHeight > 0f) {
        mod = mod.heightIn(
            min = if (layout.minHeight > 0f) layout.minHeight.dp else Dp.Unspecified,
            max = if (layout.maxHeight > 0f) layout.maxHeight.dp else Dp.Unspecified
        )
    }

    return mod
}

/**
 * Build per-child modifier for flex properties (weight, fill, fixed size, margin).
 */
@Composable
private fun buildChildModifier(
    node: NativeUINode,
    isRow: Boolean,
    align: Int,
    scope: Any // ColumnScope or RowScope
): Modifier {
    val layout = node.layout
    var mod: Modifier = Modifier

    // Margins. Split into a positive part (padding, which reserves space and
    // shifts siblings) and a negative part (offset, which only moves the drawn
    // child). `Modifier.padding` THROWS on a negative dp, so the split isn't
    // cosmetic — passing `-mt-4` straight through would crash the render.
    //
    // Caveat: a negative margin therefore does NOT pull siblings on Android
    // the way it does on iOS, where FlexContainer folds margins into its own
    // arithmetic. Use negative INSETS on an absolute child for overlap that
    // must behave identically on both platforms.
    if (layout != null && (layout.marginTop != 0f || layout.marginRight != 0f ||
        layout.marginBottom != 0f || layout.marginLeft != 0f)) {
        mod = mod.padding(
            start = layout.marginLeft.coerceAtLeast(0f).dp,
            top = layout.marginTop.coerceAtLeast(0f).dp,
            end = layout.marginRight.coerceAtLeast(0f).dp,
            bottom = layout.marginBottom.coerceAtLeast(0f).dp
        )

        val negX = layout.marginLeft.coerceAtMost(0f) - layout.marginRight.coerceAtMost(0f)
        val negY = layout.marginTop.coerceAtMost(0f) - layout.marginBottom.coerceAtMost(0f)
        if (negX != 0f || negY != 0f) {
            mod = mod.offset(x = negX.dp, y = negY.dp)
        }
    }

    // Min/max size constraints (`max-w-*`, `min-h-*`, …).
    //
    // Applied BEFORE the fill/fixed/weight modifiers below so that a combo
    // like `w-full max-w-[280px]` fills *within* the 280dp bound instead of
    // filling the parent and being clamped after the fact. Compose narrows
    // constraints outer→inner, so ordering here is the whole behaviour.
    //
    // 0 means "unset" on the wire (the packed node has no companion size
    // mode for min/max), which is why each bound is gated on `> 0f`.
    mod = mod.applySizeConstraints(layout)

    // Cross axis: per-child `self-*` PLACEMENT.
    //
    // The container's Column/Row alignment parameter applies to every child
    // uniformly, so an individual child can only move via `Modifier.align()`
    // inside the layout scope. Without this, `self-center` / `self-end` only
    // affected whether the child FILLED (via the width branch below) and never
    // where it sat — a `self-end` child hugged its content but stayed on the
    // leading edge. iOS honours align_self in FlexContainer's placement switch,
    // so this was a platform divergence.
    //
    // 0 = unset (inherit the container's align-items) and STRETCH needs no
    // placement — it's expressed as fillMaxWidth/Height below — so both fall
    // through untouched.
    val alignSelf = layout?.alignSelf ?: 0
    if (alignSelf > 0 && alignSelf != AlignItems.STRETCH) {
        mod = if (isRow && scope is RowScope) {
            with(scope) {
                when (alignSelf) {
                    AlignItems.CENTER -> mod.align(Alignment.CenterVertically)
                    AlignItems.END -> mod.align(Alignment.Bottom)
                    else -> mod.align(Alignment.Top)
                }
            }
        } else if (!isRow && scope is ColumnScope) {
            with(scope) {
                when (alignSelf) {
                    AlignItems.CENTER -> mod.align(Alignment.CenterHorizontally)
                    AlignItems.END -> mod.align(Alignment.End)
                    else -> mod.align(Alignment.Start)
                }
            }
        } else mod
    }

    // Main axis: flex_grow or fill → weight
    val flexGrow = layout?.flexGrow ?: 0f
    val mainFill = if (isRow) {
        layout?.widthMode == SizeMode.FILL
    } else {
        layout?.heightMode == SizeMode.FILL
    }

    if (flexGrow > 0f || mainFill == true) {
        val weight = if (flexGrow > 0f) flexGrow else 1f
        mod = if (isRow && scope is RowScope) {
            with(scope) { mod.weight(weight) }
        } else if (!isRow && scope is ColumnScope) {
            with(scope) { mod.weight(weight) }
        } else mod
    }

    // A size bound to a shared value is applied by the node itself
    // (Modifier.boundSize), so nothing here may hold it to another one.
    val boundWidth = node.props.has("width_sv")
    val boundHeight = node.props.has("height_sv")

    // Main axis: fixed size
    if (isRow && !boundWidth && layout?.widthMode == SizeMode.FIXED && (layout.width) > 0f) {
        mod = mod.width(layout.width.dp)
    }
    if (!isRow && !boundHeight && layout?.heightMode == SizeMode.FIXED && (layout.height) > 0f) {
        mod = mod.height(layout.height.dp)
    }

    // Main axis: percent size (e.g. w-3/4 → 75). fillMaxWidth takes a fraction
    // in 0..1, so we divide the percent value by 100.
    if (isRow && layout?.widthMode == SizeMode.PERCENT && (layout.width) > 0f) {
        mod = mod.fillMaxWidth((layout.width / 100f).coerceIn(0f, 1f))
    }
    if (!isRow && layout?.heightMode == SizeMode.PERCENT && (layout.height) > 0f) {
        mod = mod.fillMaxHeight((layout.height / 100f).coerceIn(0f, 1f))
    }

    // Main axis: flex_basis (see flexBasisMainSize). Weighted children and
    // children with an authored main size get null and are left as above.
    flexBasisMainSize(node, isRow)?.let { basis ->
        mod = if (isRow) mod.width(basis.dp) else mod.heightIn(min = basis.dp)
    }

    // Cross axis: fixed or fill
    // Note: STRETCH alignment does NOT apply fillMaxWidth/fillMaxHeight.
    // In Compose, fillMaxHeight() in a Row creates a circular dependency —
    // the Row's height is determined by children, but a stretched child
    // wants the Row's height, causing the tallest fixed-size child (e.g. avatar)
    // to set the height and clip taller content. Instead, children render at
    // natural size and the Row/Column expands to fit the tallest/widest child.
    // STRETCH only matters for explicit FILL mode.
    val effectiveAlign = if ((layout?.alignSelf ?: 0) > 0) layout!!.alignSelf else align
    if (isRow) {
        when {
            boundHeight -> {}
            layout?.heightMode == SizeMode.FIXED && (layout.height) > 0f -> mod = mod.height(layout.height.dp)
            layout?.heightMode == SizeMode.PERCENT && (layout.height) > 0f ->
                mod = mod.fillMaxHeight((layout.height / 100f).coerceIn(0f, 1f))
            layout?.heightMode == SizeMode.FILL -> mod = mod.fillMaxHeight()
        }
    } else {
        // Cross-axis width fill, mirroring iOS (which proposes the full cross
        // width to column children but lets each decide). Applied only to column
        // children and never when explicitly center/end-aligned:
        //   - text  → fills so text-align (center/right) works, matching the iOS
        //             text renderer's `.frame(maxWidth: .infinity)`.
        //   - row   → fills ONLY when it must distribute its children
        //             (justify space-between/around/evenly, e.g. a label/value
        //             row). A default/justify-start row content-sizes — e.g. a
        //             chip pill — so it doesn't swallow the whole width.
        //   - other → content-sizes; columns/cards opt into full width with w-full.
        // iOS's FlexContainer stretches every column
        // child (the CSS default) — mirrored by columnChildStretches, but only
        // while the enclosing width is definite (LocalDefiniteWidth): under a
        // content-sized row child, fillMaxWidth would take the whole line.
        val stretchesWidth = LocalDefiniteWidth.current && columnChildStretches(node, align)
        when {
            boundWidth -> {}
            layout?.widthMode == SizeMode.FIXED && (layout.width) > 0f -> mod = mod.width(layout.width.dp)
            layout?.widthMode == SizeMode.PERCENT && (layout.width) > 0f ->
                mod = mod.fillMaxWidth((layout.width / 100f).coerceIn(0f, 1f))
            layout?.widthMode == SizeMode.FILL || effectiveAlign == AlignItems.STRETCH || stretchesWidth ->
                mod = mod.fillMaxWidth()
        }
    }

    return mod
}
