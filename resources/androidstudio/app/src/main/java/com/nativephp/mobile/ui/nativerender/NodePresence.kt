package com.nativephp.mobile.ui.nativerender

import android.animation.ValueAnimator
import android.os.SystemClock
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.AnimationSpec
import androidx.compose.animation.core.CubicBezierEasing
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.GraphicsContext
import androidx.compose.ui.graphics.drawscope.translate
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.layer.GraphicsLayer
import androidx.compose.ui.graphics.layer.drawLayer
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.platform.LocalGraphicsContext
import androidx.compose.ui.unit.dp
import kotlin.math.PI
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * How a node looks while it isn't quite there, for `enter` and `exit`.
 * `fade-*` moves a little while it fades, `slide-*` by the node's own size.
 *
 * iOS twin: `NativeRender/NodePresence.swift`.
 */
internal enum class NodePresence(val wire: String, val x: Int = 0, val y: Int = 0, val scale: Float = 1f) {
    FADE("fade"),
    ZOOM("zoom", scale = 0.5f),
    BOUNCE("bounce", scale = 0.3f),
    FADE_UP("fade-up", y = -1),
    FADE_DOWN("fade-down", y = 1),
    FADE_LEFT("fade-left", x = -1),
    FADE_RIGHT("fade-right", x = 1),
    SLIDE_UP("slide-up", y = -1),
    SLIDE_DOWN("slide-down", y = 1),
    SLIDE_LEFT("slide-left", x = -1),
    SLIDE_RIGHT("slide-right", x = 1);

    val fades: Boolean get() = !wire.startsWith("slide")

    fun enterSpec(millis: Int): AnimationSpec<Float> =
        if (this == BOUNCE) {
            // SwiftUI's spring(duration:bounce:) with a bounce of 0.5.
            val frequency = 2 * PI / (millis.coerceAtLeast(1) / 1000.0)
            spring(dampingRatio = 0.5f, stiffness = (frequency * frequency).toFloat())
        } else {
            tween(millis, easing = CubicBezierEasing(0.22f, 1f, 0.36f, 1f))
        }

    fun exitSpec(millis: Int): AnimationSpec<Float> = tween(
        millis,
        easing = if (this == BOUNCE) CubicBezierEasing(0.36f, 0f, 0.66f, -0.56f) else CubicBezierEasing(0.42f, 0f, 1f, 1f),
    )

    companion object {
        val STEP = 24.dp

        fun of(prop: String, props: GenericProps): NodePresence? {
            val wire = props.getString(prop, "")
            return if (wire.isEmpty()) null else entries.firstOrNull { it.wire == wire }
        }
    }
}

/**
 * When a node with `enter` was added to its screen. The next frames carry it
 * over, so that what Compose composes again later, such as rows scrolled
 * back in, doesn't come in again.
 */
internal class NodeArrival(
    /** Milliseconds after its siblings that were added in the same frame. */
    val delay: Long,
) {
    private val time = SystemClock.uptimeMillis()
    private var played = false

    /** Whether the node has yet to come in. */
    val isPending: Boolean get() = !played && SystemClock.uptimeMillis() - time < PATIENCE

    fun play() {
        played = true
    }

    companion object {
        private const val PATIENCE = 1000L

        /**
         * Notes which nodes under [new] weren't in [old], the frame before
         * on the same screen. Null for a screen that has just opened.
         */
        fun mark(new: NativeUINode, old: NativeUINode?) {
            // The same node: nothing under it changed.
            if (new === old) return

            val before = old?.children?.associateBy { it.id }
            val stagger = new.props.getFloat("stagger", 0f)
            var added = 0

            for (child in new.children) {
                val previous = before?.get(child.id)?.takeIf { it.type == child.type }

                if (previous != null) {
                    if (child.arrival == null) child.arrival = previous.arrival
                } else if (child.arrival == null && child.props.has("enter")) {
                    child.arrival = NodeArrival((added * stagger).toLong())
                    added++
                }

                mark(child, previous)
            }
        }
    }
}

/** Plays a node's `enter` when it was just added. */
@Composable
internal fun Modifier.nodeEnter(node: NativeUINode): Modifier {
    val effect = NodePresence.of("enter", node.props) ?: return this
    val away = remember {
        val plays = node.arrival?.isPending == true && ValueAnimator.areAnimatorsEnabled()
        Animatable(if (plays) 1f else 0f)
    }

    LaunchedEffect(Unit) {
        if (away.value == 0f) return@LaunchedEffect
        val arrival = node.arrival
        arrival?.play()
        delay(node.props.getFloat("enter_delay", 0f).toLong() + (arrival?.delay ?: 0))
        away.animateTo(0f, effect.enterSpec(node.props.getFloat("enter_duration", if (effect == NodePresence.BOUNCE) 500f else 300f).toInt()))
    }

    return graphicsLayer {
        val now = away.value
        val travelX = if (effect.fades) NodePresence.STEP.toPx() else size.width
        val travelY = if (effect.fades) NodePresence.STEP.toPx() else size.height
        translationX = -effect.x * travelX * now
        translationY = -effect.y * travelY * now
        scaleX = 1 + (effect.scale - 1) * now
        scaleY = scaleX
        alpha = if (effect.fades) (1 - now).coerceIn(0f, 1f) else 1f
    }
}

/**
 * Where the children of one container with an `exit` play it. Compose drops
 * a child the moment it is removed, so the container keeps what it last
 * drew, and draws that under its other children until it has gone, as
 * SwiftUI does.
 */
internal class ExitHost(private val scope: CoroutineScope, private val graphics: GraphicsContext) {
    var coordinates: LayoutCoordinates? = null
    private var present: Set<Int> = emptySet()
    private val known = HashSet<Int>()
    private val leaving = mutableStateListOf<Leaving>()

    private class Leaving(val layer: GraphicsLayer, val at: Offset, val effect: NodePresence) {
        val away = Animatable(0f)
    }

    fun update(children: List<NativeUINode>) {
        present = children.mapTo(HashSet()) { it.id }
        known.addAll(present)
    }

    /**
     * Takes over the [layer] of a child that Compose dropped. Not one it
     * only composes elsewhere, or a row that scrolled away: those are still
     * among the children.
     */
    fun left(node: NativeUINode, layer: GraphicsLayer, at: Offset?) {
        val effect = NodePresence.of("exit", node.props)
        val plays = known.remove(node.id) && node.id !in present && ValueAnimator.areAnimatorsEnabled()
        if (!plays || effect == null || at == null || coordinates?.isAttached != true) {
            graphics.releaseGraphicsLayer(layer)
            return
        }

        val child = Leaving(layer, at, effect)
        leaving += child
        scope.launch {
            try {
                child.away.animateTo(1f, effect.exitSpec(node.props.getFloat("exit_duration", 200f).toInt()))
            } finally {
                leaving -= child
                graphics.releaseGraphicsLayer(layer)
            }
        }
    }

    fun modifier(): Modifier = Modifier
        .onPlaced { coordinates = it }
        .drawWithContent {
            leaving.forEach { child ->
                val now = child.away.value
                val effect = child.effect
                val travelX = if (effect.fades) NodePresence.STEP.toPx() else child.layer.size.width.toFloat()
                val travelY = if (effect.fades) NodePresence.STEP.toPx() else child.layer.size.height.toFloat()
                child.layer.alpha = if (effect.fades) (1 - now).coerceIn(0f, 1f) else 1f
                child.layer.scaleX = 1 + (effect.scale - 1) * now
                child.layer.scaleY = child.layer.scaleX
                translate(child.at.x + effect.x * travelX * now, child.at.y + effect.y * travelY * now) {
                    drawLayer(child.layer)
                }
            }
            drawContent()
        }
}

internal val LocalExitHost = compositionLocalOf<ExitHost?> { null }

/** The host for a container whose children have an `exit`, once one has. */
@Composable
internal fun rememberExitHost(node: NativeUINode): ExitHost? {
    val needed = remember { booleanArrayOf(false) }
    if (!needed[0]) needed[0] = node.children.any { it.props.has("exit") }

    val scope = rememberCoroutineScope()
    val graphics = LocalGraphicsContext.current
    val host = remember { ExitHost(scope, graphics) }
    // While composing, so it knows who is left before the others are dropped.
    host.update(node.children)

    return if (needed[0]) host else null
}

/** Keeps what a child with an `exit` draws, for its container to play it with. */
@Composable
internal fun Modifier.nodeExit(node: NativeUINode): Modifier {
    if (!node.props.has("exit")) return this
    val host = LocalExitHost.current ?: return this

    val graphics = LocalGraphicsContext.current
    val layer = remember { graphics.createGraphicsLayer() }
    val place = remember { arrayOfNulls<Offset>(1) }

    DisposableEffect(host) {
        onDispose { host.left(node, layer, place[0]) }
    }

    return this
        .onPlaced { child ->
            host.coordinates?.takeIf { it.isAttached }?.let { place[0] = it.localPositionOf(child, Offset.Zero) }
        }
        .drawWithContent {
            layer.record { this@drawWithContent.drawContent() }
            drawLayer(layer)
        }
}
