package com.nativephp.mobile.bridge.functions

import android.os.Handler
import android.os.Looper
import com.nativephp.mobile.bridge.BridgeFunction
import com.nativephp.mobile.ui.nativerender.SharedValueAnimator
import com.nativephp.mobile.ui.nativerender.SharedValueMotion
import com.nativephp.mobile.ui.nativerender.SharedValueWatcher

/**
 * Bridge functions behind `Native\Mobile\Edge\SharedValue`.
 * Namespace: "SharedValue.*"
 *
 * All answer at once. The value moves on the main thread, and PHP isn't
 * told about its frames, only about its end when it asked with a token, and
 * about changes of what it watches.
 *
 * iOS twin: `Bridge/Functions/SharedValueFunctions.swift`.
 */
object SharedValueFunctions {

    /**
     * Play a motion on a shared value.
     * Parameters:
     *   - id: int
     *   - initial: float, where a value the store hasn't seen is
     *   - from: (optional) float, where to start instead of where it is
     *   - token: (optional) string, posted to PHP in `__sharedValueFinished`
     *     once the motion has reached its end
     *   - steps, times, reverse, wait, essential: see `Motion::toArray()` in PHP
     * Returns:
     *   - success: boolean, false when the motion isn't a valid one
     */
    class Animate : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val id = (parameters["id"] as? Number)?.toInt()?.takeIf { it > 0 }
            val motion = SharedValueMotion.parse(parameters)
            if (id == null || motion == null) {
                return mapOf("success" to false, "error" to "Invalid motion")
            }

            val from = SharedValueMotion.number(parameters["from"])
            val initial = SharedValueMotion.number(parameters["initial"]) ?: 0.0
            val token = parameters["token"] as? String

            Handler(Looper.getMainLooper()).post {
                SharedValueAnimator.animate(id, motion, from, initial, token)
            }

            return mapOf("success" to true)
        }
    }

    /**
     * Stop the motion of a shared value where it is.
     * Parameters:
     *   - id: int
     * Returns:
     *   - success: boolean
     */
    class Stop : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val id = (parameters["id"] as? Number)?.toInt()
                ?: return mapOf("success" to false, "error" to "Missing id")

            Handler(Looper.getMainLooper()).post { SharedValueAnimator.stop(id) }

            return mapOf("success" to true)
        }
    }

    /**
     * Tell PHP when a value, or a formula of values, changes. Posted in
     * `__sharedValueChanged` with the token and the new value.
     * Parameters:
     *   - token: string
     *   - ref: string, see `SharedValueFormula`
     *   - value: float, what PHP takes it to be now
     * Returns:
     *   - success: boolean
     */
    class Watch : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val token = parameters["token"] as? String
            val ref = parameters["ref"] as? String
            val value = SharedValueMotion.number(parameters["value"])
            if (token == null || ref == null || value == null) {
                return mapOf("success" to false, "error" to "Invalid watch")
            }

            Handler(Looper.getMainLooper()).post { SharedValueWatcher.watch(token, ref, value) }

            return mapOf("success" to true)
        }
    }

    /**
     * PHP is done with the last change of what it watches, and can take the
     * next.
     * Parameters:
     *   - token: string
     * Returns:
     *   - success: boolean
     */
    class Heard : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> =
            withToken(parameters, SharedValueWatcher::heard)
    }

    /**
     * Stop telling PHP about a value.
     * Parameters:
     *   - token: string
     * Returns:
     *   - success: boolean
     */
    class Unwatch : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> =
            withToken(parameters, SharedValueWatcher::unwatch)
    }

    private fun withToken(parameters: Map<String, Any>, act: (String) -> Unit): Map<String, Any> {
        val token = parameters["token"] as? String
            ?: return mapOf("success" to false, "error" to "Missing token")

        Handler(Looper.getMainLooper()).post { act(token) }

        return mapOf("success" to true)
    }
}
