package com.nativephp.mobile.ui.nativerender

import android.animation.ValueAnimator
import android.os.SystemClock
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.CubicBezierEasing
import androidx.compose.animation.core.Easing
import androidx.compose.animation.core.TweenSpec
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
import androidx.compose.ui.graphics.TransformOrigin
import androidx.compose.ui.graphics.drawscope.translate
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.layer.GraphicsLayer
import androidx.compose.ui.graphics.layer.drawLayer
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.platform.LocalGraphicsContext
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.toSize
import kotlin.reflect.KMutableProperty1
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * How a node looks while it isn't quite there, for `enter` and `exit`: a few
 * looks along the way, from the first (0) to the last (1). `enter` ends, and
 * `exit` begins, with the node as it is.
 *
 * PHP makes them, out of an effect it knows by name or one of your own
 * (`Presence.php`). On the wire they are rows of numbers behind the names
 * they go by: `opacity,translate-y;0,0,24;1,1,0`.
 *
 * iOS twin: `NativeRender/NodePresence.swift`.
 */
internal class NodePresence private constructor(
    private val parts: List<KMutableProperty1<Look, Float>?>,
    private val times: FloatArray,
    private val rows: List<FloatArray>,
) {
    /** What can be different about a node. */
    data class Look(
        var opacity: Float = 1f,
        var translateX: Float = 0f,
        var translateY: Float = 0f,
        /** In parts of the node's own size. */
        var shiftX: Float = 0f,
        var shiftY: Float = 0f,
        var scale: Float = 1f,
        var scaleX: Float = 1f,
        var scaleY: Float = 1f,
        var rotate: Float = 0f,
        var rotateX: Float = 0f,
        var rotateY: Float = 0f,
        var skewX: Float = 0f,
        var skewY: Float = 0f,
    )

    val skews: Boolean = parts.any { it == Look::skewX || it == Look::skewY }

    /**
     * [progress] is 0 at the first row and 1 at the last. An easing that goes
     * past either carries on along the same line.
     */
    fun look(progress: Float): Look {
        val after = (1 until rows.size).firstOrNull { progress < times[it] } ?: (rows.size - 1)
        val from = after - 1
        val part = if (times[after] > times[from]) (progress - times[from]) / (times[after] - times[from]) else 1f

        val look = Look()
        parts.forEachIndexed { index, name ->
            name?.set(look, rows[from][index] + part * (rows[after][index] - rows[from][index]))
        }
        return look
    }

    companion object {
        private val PARTS = mapOf(
            "opacity" to Look::opacity,
            "translate-x" to Look::translateX, "translate-y" to Look::translateY,
            "shift-x" to Look::shiftX, "shift-y" to Look::shiftY,
            "scale" to Look::scale, "scale-x" to Look::scaleX, "scale-y" to Look::scaleY,
            "rotate" to Look::rotate, "rotate-x" to Look::rotateX, "rotate-y" to Look::rotateY,
            "skew-x" to Look::skewX, "skew-y" to Look::skewY,
        )

        /** An app uses a few of them, on many nodes. Main thread only. */
        private val known = HashMap<String, NodePresence?>()

        fun of(prop: String, props: GenericProps): NodePresence? {
            val wire = props.getString(prop, "")
            if (wire.isEmpty()) return null
            if (known.size >= 256) known.clear()
            return known.getOrPut(wire) { parse(wire) }
        }

        /**
         * Null for one it can't read. A part it doesn't know, from PHP code
         * newer than the shell, stays as it is.
         */
        fun parse(wire: String): NodePresence? {
            val lines = wire.split(";").map { it.split(",") }
            if (lines.size < 3) return null

            val names = lines.first()
            val rows = lines.drop(1).map { line ->
                val numbers = line.map { it.toFloatOrNull() ?: return null }
                if (numbers.size != names.size + 1) return null
                numbers.toFloatArray()
            }
            return NodePresence(
                parts = names.map { PARTS[it] },
                times = FloatArray(rows.size) { rows[it][0] },
                rows = rows.map { it.copyOfRange(1, it.size) },
            )
        }

        fun spec(prop: String, props: GenericProps, usually: Float): TweenSpec<Float> = tween(
            props.getFloat("${prop}_duration", usually).toInt().coerceAtLeast(0),
            easing = SharedValueEasing.named("${prop}_easing", props)?.forCompose() ?: EaseInOut,
        )
    }
}

/** As SwiftUI's, and CSS's. */
private val EaseInOut = CubicBezierEasing(0.42f, 0f, 0.58f, 1f)

internal fun SharedValueEasing.forCompose() = Easing { value(it.toDouble()).toFloat() }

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
         * on the same screen. Null for a screen that has just opened. What a
         * container with `skip-enter` begins with counts as having been there.
         */
        fun mark(new: NativeUINode, old: NativeUINode?, skipping: Boolean = false) {
            // The same node: nothing under it changed.
            if (new === old) return

            val before = old?.children?.associateBy { it.id }
            val skips = old == null && (skipping || new.props.getBool("skip_enter"))
            val stagger = new.props.getFloat("stagger", 0f)
            var added = 0

            for (child in new.children) {
                val previous = before?.get(child.id)?.takeIf { it.type == child.type }

                if (previous != null) {
                    if (child.arrival == null) child.arrival = previous.arrival
                } else if (child.arrival == null && !skips && child.props.has("enter")) {
                    child.arrival = NodeArrival((added * stagger).toLong())
                    added++
                }

                mark(child, previous, skips)
            }
        }
    }
}

/** Plays a node's `enter` when it was just added. */
@Composable
internal fun Modifier.nodeEnter(node: NativeUINode): Modifier {
    val effect = NodePresence.of("enter", node.props) ?: return this
    val progress = remember { Animatable(if (node.arrival?.isPending == true) 0f else 1f) }

    LaunchedEffect(Unit) {
        if (progress.value == 1f) return@LaunchedEffect
        val arrival = node.arrival
        arrival?.play()
        if (ValueAnimator.areAnimatorsEnabled()) {
            delay(node.props.getFloat("enter_delay", 0f).toLong() + (arrival?.delay ?: 0))
            progress.animateTo(1f, NodePresence.spec("enter", node.props, 300f))
        } else {
            progress.snapTo(1f)
        }
        val callback = node.props.getInt("on_entered", 0)
        if (callback != 0) NativeElementBridge.sendPressEvent(callback, node.id)
    }

    val shown = graphicsLayer {
        val now = progress.value
        // At the end it is the node as it is, whatever an easing makes of 1.
        if (now == 1f && !progress.isRunning) return@graphicsLayer
        val look = effect.look(now)
        translationX = look.translateX.dp.toPx() + look.shiftX * size.width
        translationY = look.translateY.dp.toPx() + look.shiftY * size.height
        scaleX = look.scale * look.scaleX
        scaleY = look.scale * look.scaleY
        rotationZ = look.rotate
        rotationX = look.rotateX
        rotationY = look.rotateY
        cameraDistance = cameraDistance(USUAL_PERSPECTIVE, density)
        alpha = look.opacity.coerceIn(0f, 1f)
    }
    if (!effect.skews) return shown

    return shown.nodeSkew(TransformOrigin.Center) {
        val now = progress.value
        if (now == 1f && !progress.isRunning) Offset.Zero else effect.look(now).let { Offset(it.skewX, it.skewY) }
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

    private class Leaving(val layer: GraphicsLayer, val at: Offset, val effect: NodePresence, val skewed: GraphicsLayer?) {
        val progress = Animatable(0f)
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
        val plays = node.id !in present && known.remove(node.id) && ValueAnimator.areAnimatorsEnabled()
        if (!plays || effect == null || at == null || coordinates?.isAttached != true) {
            graphics.releaseGraphicsLayer(layer)
            return
        }

        // A layer can't lean over, so one that does is drawn into another.
        val child = Leaving(layer, at, effect, if (effect.skews) graphics.createGraphicsLayer() else null)
        leaving += child
        scope.launch {
            try {
                child.progress.animateTo(1f, NodePresence.spec("exit", node.props, 200f))
            } finally {
                leaving -= child
                graphics.releaseGraphicsLayer(layer)
                child.skewed?.let { graphics.releaseGraphicsLayer(it) }
            }
        }
    }

    fun modifier(): Modifier = Modifier
        .onPlaced { coordinates = it }
        .drawWithContent {
            leaving.forEach { child ->
                val look = child.effect.look(child.progress.value)
                val size = child.layer.size
                val layer = child.skewed?.apply {
                    record(size) {
                        skewed(TransformOrigin.Center, look.skewX, look.skewY, size.toSize()) { drawLayer(child.layer) }
                    }
                } ?: child.layer

                layer.alpha = look.opacity.coerceIn(0f, 1f)
                layer.scaleX = look.scale * look.scaleX
                layer.scaleY = look.scale * look.scaleY
                layer.rotationZ = look.rotate
                layer.rotationX = look.rotateX
                layer.rotationY = look.rotateY
                layer.cameraDistance = cameraDistance(USUAL_PERSPECTIVE, density)
                translate(
                    child.at.x + look.translateX.dp.toPx() + look.shiftX * size.width,
                    child.at.y + look.translateY.dp.toPx() + look.shiftY * size.height,
                ) { drawLayer(layer) }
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

    return if (needed[0]) exitHost(node) else null
}

@Composable
private fun exitHost(node: NativeUINode): ExitHost {
    val scope = rememberCoroutineScope()
    val graphics = LocalGraphicsContext.current
    val host = remember { ExitHost(scope, graphics) }
    // While composing, so it knows who is left before the others are dropped.
    host.update(node.children)

    return host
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

/** How far away the eye is, in points, for nodes that don't say: as iOS's `NodeTurnEffect`. */
internal const val USUAL_PERSPECTIVE = 576f

/**
 * The `cameraDistance` that puts the eye [points] away from what a layer turns.
 * Compose counts in lots of 72 pixels, so the [density] comes into it: its own
 * default of 8 is nearer by on every sharper screen.
 */
internal fun cameraDistance(points: Float, density: Float): Float = points.coerceAtLeast(1f) * density / 72
