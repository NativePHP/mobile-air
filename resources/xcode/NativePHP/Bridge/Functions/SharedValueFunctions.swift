import Foundation

/// Bridge functions behind `Native\Mobile\Edge\SharedValue`.
/// Namespace: "SharedValue.*"
///
/// Both answer at once. The value moves on the main thread, and PHP isn't
/// told about its frames, only about its end when it asked with a token.
///
/// Android twin: `bridge/functions/SharedValueFunctions.kt`.
enum SharedValueFunctions {

    // MARK: - SharedValue.Animate

    /// Play a motion on a shared value.
    /// Parameters:
    ///   - id: int
    ///   - initial: float, where a value the store hasn't seen is
    ///   - from: (optional) float, where to start instead of where it is
    ///   - token: (optional) string, posted to PHP in `__sharedValueFinished`
    ///     once the motion has reached its end
    ///   - steps, times, reverse, wait: see `Motion::toArray()` in PHP
    /// Returns:
    ///   - success: boolean, false when the motion isn't a valid one
    class Animate: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard let id = (parameters["id"] as? NSNumber)?.intValue, id > 0,
                  let motion = SharedValueMotion(parameters: parameters) else {
                return ["success": false, "error": "Invalid motion"]
            }

            let from = SharedValueMotion.number(parameters["from"])
            let initial = SharedValueMotion.number(parameters["initial"]) ?? 0
            let token = parameters["token"] as? String

            DispatchQueue.main.async {
                SharedValueAnimator.shared.animate(id, motion, from: from, initial: initial, token: token)
            }

            return ["success": true]
        }
    }

    // MARK: - SharedValue.Stop

    /// Stop the motion of a shared value where it is.
    /// Parameters:
    ///   - id: int
    /// Returns:
    ///   - success: boolean
    class Stop: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard let id = (parameters["id"] as? NSNumber)?.intValue else {
                return ["success": false, "error": "Missing id"]
            }

            DispatchQueue.main.async {
                SharedValueAnimator.shared.stop(id)
            }

            return ["success": true]
        }
    }
}
