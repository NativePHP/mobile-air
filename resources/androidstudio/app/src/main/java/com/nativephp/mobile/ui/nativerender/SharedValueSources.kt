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
import android.view.View
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.ime
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalView
import kotlin.math.sqrt

/**
 * Drives the values that belong to the device: the keyboard and the tilt
 * (`SharedValue::keyboard()`, `tiltX()` and `tiltY()` in PHP). The sensor
 * runs while something on screen reads the tilt. Main thread only.
 *
 * iOS twin: `NativeRender/SharedValueSources.swift`.
 */
internal object SharedValueSources {
    const val KEYBOARD = -1
    const val TILT_X = -2
    const val TILT_Y = -3

    private val tilt = TiltTracker()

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
            tilt.attach(view)
            onDispose { tilt.detach(view) }
        }
    }

    /** Something on screen reads the value now, so it has to be kept up to date. */
    fun isRead(id: Int) {
        if (id == TILT_X || id == TILT_Y) tilt.isRead()
    }
}

/**
 * Runs the gravity sensor while something follows the tilt. Whoever does
 * reads the value again after each change; once nothing has for a while,
 * nothing on screen shows it anymore.
 */
private class TiltTracker : SensorEventListener {
    private val handler = Handler(Looper.getMainLooper())
    private var view: View? = null
    private var manager: SensorManager? = null
    private var running = false
    private var starting = false

    /** Something wanted the tilt before there was a view to start it with. */
    private var wanted = false

    /** When the first change was written that nothing has read. */
    private var unreadSince: Long? = null
    private var last: SharedValueTilt? = null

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
        unreadSince = null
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
        val gravity = sensors.getDefaultSensor(Sensor.TYPE_GRAVITY)
            ?: sensors.getDefaultSensor(Sensor.TYPE_ACCELEROMETER)
            ?: return

        manager = sensors
        running = sensors.registerListener(this, gravity, SensorManager.SENSOR_DELAY_GAME, handler)
    }

    private fun stop() {
        manager?.unregisterListener(this)
        running = false
    }

    override fun onSensorChanged(event: SensorEvent) {
        val (x, y, z) = event.values
        val length = sqrt(x * x + y * y + z * z).toDouble()
        if (length == 0.0) return

        val now = SystemClock.uptimeMillis()
        // Surface.ROTATION_90 is 1: the device turned counterclockwise once.
        val tilt = SharedValueTilt.of(x / length, y / length, view?.display?.rotation ?: 0)

        if (tilt != last) {
            last = tilt
            unreadSince = unreadSince ?: now
            SharedValueStore.write(SharedValueSources.TILT_X, tilt.x.toFloat())
            SharedValueStore.write(SharedValueSources.TILT_Y, tilt.y.toFloat())
        }

        // With animations removed the first reading is where it stays.
        val isUnread = unreadSince?.let { now - it > PATIENCE } ?: false
        if (isUnread || !ValueAnimator.areAnimatorsEnabled()) {
            wanted = false
            stop()
        }
    }

    override fun onAccuracyChanged(sensor: Sensor?, accuracy: Int) {}

    private companion object {
        const val PATIENCE = 2000L
    }
}
