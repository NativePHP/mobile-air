package com.nativephp.mobile.ui.nativerender

import android.animation.ValueAnimator
import android.content.Context
import android.hardware.Sensor
import android.hardware.SensorEvent
import android.hardware.SensorEventListener
import android.hardware.SensorManager
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.view.Choreographer
import android.view.View
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.ime
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalView
import kotlin.math.roundToInt
import kotlin.math.sqrt

/**
 * Drives the values that belong to the device: the keyboard, the tilt, the
 * clock and the sensors (`SharedValue::keyboard()`, `tiltX()`, `tiltY()`,
 * `clock()` and `sensor()` in PHP). Each but the first runs while something
 * on screen reads it. Main thread only.
 *
 * iOS twin: `NativeRender/SharedValueSources.swift`.
 */
internal object SharedValueSources {
    const val KEYBOARD = -1
    const val TILT_X = -2
    const val TILT_Y = -3
    const val CLOCK = -4

    /** The first axis of the first sensor. Each sensor has the next three. */
    const val FIRST_SENSOR = -10
    const val LAST_SENSOR = -24

    private val tilt = SensorTracker(TILT_X, listOf(Sensor.TYPE_GRAVITY, Sensor.TYPE_ACCELEROMETER)) { (x, y, z), view ->
        val length = sqrt(x * x + y * y + z * z).toDouble()
        if (length == 0.0) return@SensorTracker null
        // Surface.ROTATION_90 is 1: the device turned counterclockwise once.
        val tilt = SharedValueTilt.of(x / length, y / length, view?.display?.rotation ?: 0)
        floatArrayOf(tilt.x.toFloat(), tilt.y.toFloat())
    }

    /** In the order of their ids. */
    private val sensors = listOf(
        listOf(Sensor.TYPE_LINEAR_ACCELERATION) to SensorReading::acceleration,
        listOf(Sensor.TYPE_GYROSCOPE) to SensorReading::turning,
        listOf(Sensor.TYPE_GRAVITY, Sensor.TYPE_ACCELEROMETER) to SensorReading::gravity,
        listOf(Sensor.TYPE_MAGNETIC_FIELD) to SensorReading::acceleration,
        listOf(Sensor.TYPE_GAME_ROTATION_VECTOR, Sensor.TYPE_ROTATION_VECTOR) to SensorReading.Rotation()::angles,
    ).mapIndexed { index, (types, read) ->
        SensorTracker(FIRST_SENSOR - 3 * index, types) { values, _ -> SensorReading.rounded(read(values)) }
    }

    private val clock = ClockTracker()
    private val trackers = sensors + tilt

    /** Goes once at the root of the app's content. */
    @Composable
    fun Observe() {
        val view = LocalView.current
        val density = LocalDensity.current
        val ime = WindowInsets.ime

        LaunchedEffect(ime, density) {
            snapshotFlow { ime.getBottom(density) }.collect { bottom ->
                SharedValueStore.write(KEYBOARD, bottom / density.density)
            }
        }

        DisposableEffect(view) {
            trackers.forEach { it.attach(view) }
            onDispose { trackers.forEach { it.detach(view) } }
        }
    }

    /** Something on screen reads the value now, so it has to be kept up to date. */
    fun isRead(id: Int) {
        when (id) {
            TILT_X, TILT_Y -> tilt.isRead()
            CLOCK -> clock.isRead()
            in LAST_SENSOR..FIRST_SENSOR -> sensors[(FIRST_SENSOR - id) / 3].isRead()
        }
    }
}

/** What Android's sensors say, in the units and directions PHP promises. */
internal object SensorReading {
    fun acceleration(values: FloatArray): FloatArray = values.copyOf(3)

    /** From radians to degrees a second. */
    fun turning(values: FloatArray): FloatArray = FloatArray(3) { degrees(values[it]) }

    /** Android has what holds the device up, which is the other way. */
    fun gravity(values: FloatArray): FloatArray = FloatArray(3) { -values[it] }

    /** Which way the device is turned: around its yaw from where it was at first. */
    class Rotation {
        private val matrix = FloatArray(9)
        private val orientation = FloatArray(3)
        private var first: Float? = null

        fun angles(values: FloatArray): FloatArray {
            SensorManager.getRotationMatrixFromVector(matrix, values)
            SensorManager.getOrientation(matrix, orientation)
            // Android counts it clockwise.
            val yaw = degrees(-orientation[0])
            val start = first ?: yaw.also { first = it }
            return floatArrayOf(halfTurns(yaw - start), degrees(-orientation[1]), degrees(orientation[2]))
        }
    }

    /** So that a device lying still draws nothing. */
    fun rounded(values: FloatArray): FloatArray =
        FloatArray(values.size) { if (values[it].isNaN()) 0f else (values[it] * 100).roundToInt() / 100f }

    /** From -180 to 180. */
    fun halfTurns(degrees: Float): Float {
        val turned = (degrees + 180) % 360
        return (if (turned < 0) turned + 360 else turned) - 180
    }

    private fun degrees(radians: Float): Float = Math.toDegrees(radians.toDouble()).toFloat()
}

/**
 * Whether anything still shows a value. Whatever does reads it again after
 * each change; once nothing has for a while, nothing on screen shows it
 * anymore.
 */
internal class Unread {
    /** When the first change was written that nothing has read. */
    private var since: Long? = null

    fun isRead() {
        since = null
    }

    fun written(millis: Long) {
        since = since ?: millis
    }

    fun isAbandoned(millis: Long): Boolean = since?.let { millis - it > PATIENCE } ?: false

    private companion object {
        const val PATIENCE = 2000L
    }
}

/**
 * Runs a sensor while something follows the values it gives, which have the
 * ids from [firstId] down. [read] is null for a reading that says nothing.
 */
private class SensorTracker(
    private val firstId: Int,
    /** The one to use, and what does as well on a device without it. */
    private val types: List<Int>,
    private val read: (FloatArray, View?) -> FloatArray?,
) : SensorEventListener {
    private val handler = Handler(Looper.getMainLooper())
    private var view: View? = null
    private var manager: SensorManager? = null
    private var running = false
    private var starting = false

    /** Something wanted it before there was a view to start it with. */
    private var wanted = false
    private val unread = Unread()
    private var last: FloatArray? = null

    fun attach(view: View) {
        this.view = view
        if (wanted) isRead()
    }

    fun detach(view: View) {
        if (this.view !== view) return
        stop()
        this.view = null
    }

    fun isRead() {
        unread.isRead()
        wanted = true
        if (running || starting || (last != null && !ValueAnimator.areAnimatorsEnabled())) return

        // Not while Compose is drawing.
        starting = true
        handler.post { start() }
    }

    private fun start() {
        starting = false
        val context = view?.context ?: return
        val sensors = context.getSystemService(Context.SENSOR_SERVICE) as? SensorManager ?: return
        val sensor = types.firstNotNullOfOrNull { sensors.getDefaultSensor(it) } ?: return

        manager = sensors
        running = sensors.registerListener(this, sensor, SensorManager.SENSOR_DELAY_GAME, handler)
    }

    private fun stop() {
        manager?.unregisterListener(this)
        running = false
    }

    override fun onSensorChanged(event: SensorEvent) {
        val numbers = read(event.values, view) ?: return
        val now = SystemClock.uptimeMillis()

        numbers.forEachIndexed { axis, number ->
            if (last?.get(axis) == number) return@forEachIndexed
            unread.written(now)
            SharedValueStore.write(firstId - axis, number)
        }
        last = numbers

        // With animations removed the first reading is where it stays.
        if (unread.isAbandoned(now) || !ValueAnimator.areAnimatorsEnabled()) {
            wanted = false
            stop()
        }
    }

    override fun onAccuracyChanged(sensor: Sensor?, accuracy: Int) {}
}

/** Counts the seconds while something follows the clock. */
private class ClockTracker {
    private val unread = Unread()
    private var running = false
    private var elapsed = 0.0
    private var last: Long? = null

    fun isRead() {
        unread.isRead()
        if (running || !ValueAnimator.areAnimatorsEnabled()) return
        running = true
        last = null
        Choreographer.getInstance().postFrameCallback(::frame)
    }

    private fun frame(nanos: Long) {
        // An app that was away goes on where it left off.
        elapsed += ((nanos - (last ?: nanos)) / 1e9).coerceIn(0.0, 0.1)
        last = nanos

        val now = nanos / 1_000_000
        unread.written(now)
        SharedValueStore.write(SharedValueSources.CLOCK, elapsed.toFloat())

        if (unread.isAbandoned(now) || !ValueAnimator.areAnimatorsEnabled()) {
            running = false
        } else {
            Choreographer.getInstance().postFrameCallback(::frame)
        }
    }
}
