import Foundation

/// Tells PHP when a value it watches has changed (`SharedValue::onChange()`).
/// PHP is far slower than the screen, so each watched value has one change
/// on its way at most: the next is sent once PHP says it has `heard` the
/// last, and is then the latest there is. Main thread only.
///
/// Android twin: `ui/nativerender/SharedValueWatcher.kt`.
final class SharedValueWatcher {
    static let shared = SharedValueWatcher()

    private struct Watched {
        let formula: SharedValueFormula
        var last: Float
        var isOnItsWay = false
    }

    private var watched: [String: Watched] = [:]
    private var scheduled = false

    /// `last` is what PHP takes the value to be.
    func watch(_ token: String, _ ref: String, last: Double) {
        guard let formula = SharedValueFormula(ref) else { return }
        watched[token] = Watched(formula: formula, last: Float(last))
        schedule()
    }

    func unwatch(_ token: String) {
        watched[token] = nil
    }

    /// PHP is done with the last change.
    func heard(_ token: String) {
        watched[token]?.isOnItsWay = false
        schedule()
    }

    func written(_ id: Int) {
        guard !watched.isEmpty, !scheduled else { return }
        if watched.values.contains(where: { $0.formula.ids.contains(id) }) { schedule() }
    }

    /// After the frame, once every value that moves in it has done so.
    private func schedule() {
        guard !scheduled, !watched.isEmpty else { return }
        scheduled = true
        DispatchQueue.main.async { self.tell() }
    }

    private func tell() {
        scheduled = false

        for (token, item) in watched {
            guard let value = SharedValueStore.shared.value(of: item.formula),
                  !item.isOnItsWay, Float(value) != item.last else { continue }

            watched[token]?.last = Float(value)
            watched[token]?.isOnItsWay = true
            NativeElementBridge.sendNativeEvent(
                eventName: "__sharedValueChanged",
                payloadJson: bridgeJsonString(["token": token, "value": value])
            )
        }
    }
}
