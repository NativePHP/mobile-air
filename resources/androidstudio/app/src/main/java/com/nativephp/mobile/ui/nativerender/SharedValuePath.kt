package com.nativephp.mobile.ui.nativerender

import androidx.compose.ui.graphics.Path

/**
 * The line of a `<native:path>`, and one that turns into others along with a
 * shared value.
 *
 * PHP has brought it down to four commands with the numbers for them behind
 * each, all from the top left: `M10 10L20 10C20 15 15 20 10 20Z`. The paths
 * that turn into each other have the same commands, so only numbers move.
 *
 * iOS twin: `NativeRender/SharedValuePath.swift`.
 */
class SharedValuePath private constructor(internal val commands: String, internal val numbers: FloatArray) {
    /** Draws it into a box's place on the screen, in pixels. */
    fun path(scaleX: Float = 1f, scaleY: Float = 1f, left: Float = 0f, top: Float = 0f): Path {
        val path = Path()
        var at = 0
        fun x(point: Int) = numbers[at + 2 * point] * scaleX + left
        fun y(point: Int) = numbers[at + 2 * point + 1] * scaleY + top
        fun has(points: Int) = at + 2 * points <= numbers.size

        for (command in commands) {
            val points = when (command) { 'M', 'L' -> 1; 'C' -> 3; else -> 0 }
            if (!has(points)) return path
            when (command) {
                'M' -> path.moveTo(x(0), y(0))
                'L' -> path.lineTo(x(0), y(0))
                'C' -> path.cubicTo(x(0), y(0), x(1), y(1), x(2), y(2))
                else -> path.close()
            }
            at += 2 * points
        }
        return path
    }

    /** [to] some part of the way. */
    fun mixed(to: SharedValuePath, t: Float): SharedValuePath {
        if (to.numbers.size != numbers.size) return if (t < 0.5f) this else to
        return SharedValuePath(commands, FloatArray(numbers.size) { numbers[it] + t * (to.numbers[it] - numbers[it]) })
    }

    override fun equals(other: Any?): Boolean =
        other is SharedValuePath && commands == other.commands && numbers.contentEquals(other.numbers)

    override fun hashCode(): Int = 31 * commands.hashCode() + numbers.contentHashCode()

    /** Paths by the number a shared value has for each. */
    class Stops private constructor(private val input: DoubleArray, private val paths: List<SharedValuePath>) {
        fun path(value: Double): SharedValuePath {
            if (value <= input[0]) return paths[0]
            for (i in 1 until input.size) {
                if (value > input[i]) continue
                val t = (value - input[i - 1]) / (input[i] - input[i - 1])
                return paths[i - 1].mixed(paths[i], t.toFloat())
            }
            return paths.last()
        }

        companion object {
            /** Null unless there is a path for every stop. */
            fun parse(input: String, paths: String): Stops? {
                val stops = input.split(",").mapNotNull { it.toDoubleOrNull() }
                val lines = paths.split("|").filter { it.isNotEmpty() }.map { SharedValuePath.parse(it) }
                return if (stops.isEmpty() || stops.size != lines.size) null else Stops(stops.toDoubleArray(), lines)
            }
        }
    }

    companion object {
        fun parse(data: String): SharedValuePath {
            val commands = StringBuilder()
            val numbers = ArrayList<Float>()
            var start = 0

            fun finish(end: Int) {
                if (end > start) numbers += data.substring(start, end).toFloatOrNull() ?: 0f
                start = end + 1
            }

            data.forEachIndexed { index, letter ->
                if (letter == 'M' || letter == 'L' || letter == 'C' || letter == 'Z') {
                    finish(index)
                    commands.append(letter)
                } else if (letter == ' ') {
                    finish(index)
                }
            }
            finish(data.length)

            return SharedValuePath(commands.toString(), numbers.toFloatArray())
        }
    }
}
