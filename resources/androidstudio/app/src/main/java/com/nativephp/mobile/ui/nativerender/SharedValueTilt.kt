package com.nativephp.mobile.ui.nativerender

import kotlin.math.asin
import kotlin.math.roundToInt

/**
 * How a device is held: degrees it leans to its right ([x]), and degrees it
 * stands up from lying flat ([y]).
 *
 * iOS twin: `NativeRender/SharedValueTilt.swift`.
 */
internal data class SharedValueTilt(val x: Double, val y: Double) {
    companion object {
        /**
         * [upX] and [upY] are the parts of the upward direction (of length
         * 1) that run along the device's right and top. [quarterTurns] is
         * how far the device is turned counterclockwise from upright, with
         * the screen turned back to face the reader.
         */
        fun of(upX: Double, upY: Double, quarterTurns: Int): SharedValueTilt {
            val (right, top) = when (quarterTurns) {
                1 -> -upY to upX
                2 -> -upX to -upY
                3 -> upY to -upX
                else -> upX to upY
            }
            return SharedValueTilt(degrees(-right), degrees(top))
        }

        /** To a tenth, so a device lying still draws nothing. */
        private fun degrees(part: Double): Double =
            (Math.toDegrees(asin(part.coerceIn(-1.0, 1.0))) * 10).roundToInt() / 10.0
    }
}
