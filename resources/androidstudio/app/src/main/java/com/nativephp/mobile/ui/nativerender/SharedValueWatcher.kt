package com.nativephp.mobile.ui.nativerender

import android.os.Handler
import android.os.Looper
import org.json.JSONObject

/**
 * Tells PHP when a value it watches has changed (`SharedValue::onChange()`).
 * PHP is far slower than the screen, so each watched value has one change on
 * its way at most: the next is sent once PHP says it has [heard] the last,
 * and is then the latest there is. Main thread only.
 *
 * iOS twin: `NativeRender/SharedValueWatcher.swift`.
 */
internal object SharedValueWatcher {
    private class Watched(val formula: SharedValueFormula, var last: Float) {
        var isOnItsWay = false
    }

    private val watched = LinkedHashMap<String, Watched>()
    private val handler by lazy { Handler(Looper.getMainLooper()) }
    private var scheduled = false

    /** [last] is what PHP takes the value to be. */
    fun watch(token: String, ref: String, last: Double) {
        watched[token] = Watched(SharedValueFormula.parse(ref) ?: return, last.toFloat())
        schedule()
    }

    fun unwatch(token: String) {
        watched.remove(token)
    }

    /** PHP is done with the last change. */
    fun heard(token: String) {
        watched[token]?.isOnItsWay = false
        schedule()
    }

    fun written(id: Int) {
        if (watched.isEmpty() || scheduled) return
        if (watched.values.any { id in it.formula.ids }) schedule()
    }

    /** After the frame, once every value that moves in it has done so. */
    private fun schedule() {
        if (scheduled || watched.isEmpty()) return
        scheduled = true
        handler.post { tell() }
    }

    private fun tell() {
        scheduled = false
        for ((token, item) in watched) {
            val value = item.formula.value(SharedValueStore.numbers)
            if (item.isOnItsWay || value.isNaN() || value.toFloat() == item.last) continue
            item.last = value.toFloat()
            item.isOnItsWay = true
            NativeElementBridge.sendNativeEvent(
                "__sharedValueChanged",
                JSONObject().put("token", token).put("value", value).toString(),
            )
        }
    }
}
