import Foundation

/// Bridge functions behind `Native\Mobile\Edge\SharedValue`.
/// Namespace: "SharedValue.*"
///
/// All answer at once. The value moves on the main thread, and PHP isn't
/// told about its frames, only about its end when it asked with a token, and
/// about changes of what it watches.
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
    ///   - steps, times, reverse, wait, essential: see `Motion::toArray()` in PHP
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

    // MARK: - SharedValue.Watch

    /// Tell PHP when a value, or a formula of values, changes. Posted in
    /// `__sharedValueChanged` with the token and the new value.
    /// Parameters:
    ///   - token: string
    ///   - ref: string, see `SharedValueFormula`
    ///   - value: float, what PHP takes it to be now
    /// Returns:
    ///   - success: boolean
    class Watch: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard let token = parameters["token"] as? String,
                  let ref = parameters["ref"] as? String,
                  let value = SharedValueMotion.number(parameters["value"]) else {
                return ["success": false, "error": "Invalid watch"]
            }

            DispatchQueue.main.async {
                SharedValueWatcher.shared.watch(token, ref, last: value)
            }

            return ["success": true]
        }
    }

    // MARK: - SharedValue.Heard

    /// PHP is done with the last change of what it watches, and can take
    /// the next.
    /// Parameters:
    ///   - token: string
    /// Returns:
    ///   - success: boolean
    class Heard: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            SharedValueFunctions.withToken(parameters) { SharedValueWatcher.shared.heard($0) }
        }
    }

    // MARK: - SharedValue.Unwatch

    /// Stop telling PHP about a value.
    /// Parameters:
    ///   - token: string
    /// Returns:
    ///   - success: boolean
    class Unwatch: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            SharedValueFunctions.withToken(parameters) { SharedValueWatcher.shared.unwatch($0) }
        }
    }

    fileprivate static func withToken(_ parameters: [String: Any], _ act: @escaping (String) -> Void) -> [String: Any] {
        guard let token = parameters["token"] as? String else {
            return ["success": false, "error": "Missing token"]
        }

        DispatchQueue.main.async { act(token) }

        return ["success": true]
    }
}
