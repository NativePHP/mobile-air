package com.nativephp.mobile.ui.nativerender

import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Matrix
import androidx.compose.ui.graphics.TransformOrigin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.withTransform
import kotlin.math.abs
import kotlin.math.tan

/**
 * Leans what comes after it over, by the [degrees] it reads while drawing.
 * Compose's own layers can't, so this only draws it so: it goes inside the
 * layer that scales and turns the node, and taps land where it would be
 * upright.
 */
internal fun Modifier.nodeSkew(origin: TransformOrigin, degrees: () -> Offset): Modifier = drawWithContent {
    val (x, y) = degrees()
    skewed(origin, x, y, size) { this@drawWithContent.drawContent() }
}

/** iOS does the same in `NodeTurnEffect`. */
internal inline fun DrawScope.skewed(origin: TransformOrigin, x: Float, y: Float, size: Size, draw: DrawScope.() -> Unit) {
    if (x == 0f && y == 0f) return draw()

    val (leanX, leanY) = lean(x) to lean(y)
    val matrix = Matrix()
    matrix[1, 0] = leanX
    matrix[0, 1] = leanY
    matrix[3, 0] = -leanX * size.height * origin.pivotFractionY
    matrix[3, 1] = -leanY * size.width * origin.pivotFractionX
    withTransform({ transform(matrix) }, draw)
}

/** Just short of lying flat, where there is nothing left to see. */
internal fun lean(degrees: Float): Float {
    val angle = Math.toRadians(degrees.toDouble())
    return tan(if (abs(kotlin.math.cos(angle)) < 0.0001) angle + 0.0002 else angle).toFloat()
}
