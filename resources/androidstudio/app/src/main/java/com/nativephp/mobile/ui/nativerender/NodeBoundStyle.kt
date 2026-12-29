package com.nativephp.mobile.ui.nativerender

import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.draw.dropShadow
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.RoundRect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.geometry.toRect
import androidx.compose.ui.graphics.BlurEffect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathFillType
import androidx.compose.ui.graphics.TileMode
import androidx.compose.ui.graphics.drawOutline
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp

/** What [boundNodeStyle] draws from shared values. */
internal val BOUND_STYLES = listOf(
    "bg_sv", "border-color_sv", "border-width_sv", "border-radius_sv",
    "radius_tl_sv", "radius_tr_sv", "radius_br_sv", "radius_bl_sv",
    "elevation_sv", "blur_sv", "glow_radius_sv", "glow_opacity_sv", "glow_color_sv",
    "gradient_from_sv", "gradient_via_sv", "gradient_to_sv",
)

/** Whether a node's corners follow shared values. */
internal fun bindsCorners(props: GenericProps): Boolean =
    props.has("border-radius_sv") || (props.has("radius_tl") && BOUND_CORNERS.any { props.has(it) })

private val BOUND_CORNERS = listOf("radius_tl_sv", "radius_tr_sv", "radius_br_sv", "radius_bl_sv")

/** A node's corners as they are now, in dp: clockwise from the top left. */
internal class BoundCorners(private val literal: Float, private val props: GenericProps) {
    private val isSided = props.has("radius_tl")

    fun now(): FloatArray = if (isSided) {
        floatArrayOf(corner("radius_tl"), corner("radius_tr"), corner("radius_br"), corner("radius_bl"))
    } else {
        val radius = (SharedValueStore.bound("border-radius", props, literal) ?: literal).coerceAtLeast(0f)
        FloatArray(4) { radius }
    }

    fun shape() = now().let { RoundedCornerShape(it[0].dp, it[1].dp, it[2].dp, it[3].dp) }

    private fun corner(prop: String): Float =
        (SharedValueStore.bound(prop, props) ?: props.getFloat(prop, 0f)).coerceAtLeast(0f)
}

/** Cuts a node off at its corners, which may follow shared values. */
fun Modifier.nodeClip(radius: Float, props: GenericProps): Modifier {
    if (!bindsCorners(props)) return clip(nodeShape(radius, props))
    val corners = BoundCorners(radius, props)
    return graphicsLayer {
        clip = true
        shape = corners.shape()
    }
}

/**
 * [nodeStyle] for a node with a style bound to a shared value: the same look,
 * read while it is drawn, so a frame of it composes and measures nothing.
 */
internal fun Modifier.boundNodeStyle(style: NodeStyle, props: GenericProps, isDarkMode: Boolean): Modifier {
    fun number(prop: String, literal: Float = props.getFloat(prop, 0f)): Float =
        (SharedValueStore.bound(prop, props, literal) ?: literal).coerceAtLeast(0f)

    fun binds(prop: String) = props.has("${prop}_sv")

    var mod = this
    val corners = BoundCorners(style.borderRadius, props)

    if (props.getFloat("animate-duration", 0f) <= 0f && !props.getBool("animate-loop") && !binds("opacity")) {
        mod = mod.nodeOpacity(style, props, isDarkMode)
    }

    // Around all that follows, as on iOS: the background goes soft too, and
    // past the edges of the box.
    if (binds("blur")) {
        mod = mod.graphicsLayer {
            val radius = number("blur").dp.toPx()
            renderEffect = if (radius > 0f) BlurEffect(radius, radius, TileMode.Decal) else null
        }
    }

    if (style.elevation > 0f || binds("elevation")) {
        mod = mod.graphicsLayer {
            shadowElevation = number("elevation", style.elevation).dp.toPx()
            shape = corners.shape()
        }
    }

    val glow = props.getColor("glow_color", 0)
    val hasGlow = glow != 0 || binds("glow_color")
    if (hasGlow && (binds("glow_radius") || binds("glow_opacity") || binds("glow_color") || props.getFloat("glow_radius", 0f) > 0f)) {
        // The two of `nodeStyle`: a softer outer one, a denser inner one.
        for ((size, strength) in listOf(1f to 0.55f, 0.5f to 1f)) {
            mod = mod.dropShadow(corners.shape()) {
                val color = argbToComposeColor(SharedValueStore.boundColor("glow_color", props, glow) ?: glow)
                radius = (number("glow_radius") * size).dp.toPx()
                this.color = color.copy(alpha = (color.alpha * number("glow_opacity") * strength).coerceIn(0f, 1f))
            }
        }
    }

    val darkBg = if (isDarkMode) props.getColor("dark_bg_color", 0) else 0
    val background = if (darkBg != 0) darkBg else style.bgColor
    val darkBorder = if (isDarkMode) props.getColor("dark_border_color", 0) else 0
    val border = if (darkBorder != 0) darkBorder else style.borderColor

    mod = mod.drawBehind {
        val outline = corners.shape().createOutline(size, layoutDirection, this)
        val gradient = if (binds("bg")) null else linearGradientBrush(props, isDarkMode)
        if (gradient != null) {
            drawOutline(outline, gradient)
        } else {
            val argb = SharedValueStore.boundColor("bg", props, style.bgColor) ?: background
            // A shadow or a glow needs something to be behind.
            val lifts = number("elevation", style.elevation) > 0f || (hasGlow && number("glow_radius") > 0f)
            val color = if (argb == 0 && lifts) Color.White else argbToComposeColor(argb)
            if (color.alpha > 0f) drawOutline(outline, color)
        }
    }

    if (style.borderWidth > 0f || binds("border-width")) {
        // Dashed, dotted and per-side borders keep the width they came with.
        val patterned = NodeBorder.from(props, style.borderWidth, style.borderRadius)
        mod = if (patterned != null) {
            val color = SharedValueStore.boundColor("border-color", props, style.borderColor) ?: border
            mod.nodeBorder(patterned, argbToComposeColor(color))
        } else {
            mod.drawWithContent {
                drawContent()
                val width = number("border-width", style.borderWidth).dp.toPx()
                val color = argbToComposeColor(SharedValueStore.boundColor("border-color", props, style.borderColor) ?: border)
                if (width > 0f && color.alpha > 0f) drawPath(ring(size, corners.now(), width, this), color)
            }
        }
    }

    if (!binds("blur") && props.getFloat("blur", 0f) > 0f) {
        mod = mod.nodeBlur(props.getFloat("blur", 0f))
    }

    return mod
}

/** A border [width] pixels wide, inside the edge of a box with [corners]. */
private fun ring(size: Size, corners: FloatArray, width: Float, density: Density): Path {
    val most = minOf(size.width, size.height) / 2
    fun corner(index: Int, inset: Float) =
        CornerRadius((with(density) { corners[index].dp.toPx() }.coerceAtMost(most) - inset).coerceAtLeast(0f))
    fun edge(inset: Float) = RoundRect(
        size.toRect().deflate(inset),
        topLeft = corner(0, inset), topRight = corner(1, inset), bottomRight = corner(2, inset), bottomLeft = corner(3, inset),
    )

    return Path().apply {
        fillType = PathFillType.EvenOdd
        addRoundRect(edge(0f))
        if (width < most) addRoundRect(edge(width))
    }
}
