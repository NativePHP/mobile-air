import Observation
import SwiftUI

/// Per-process registry of numeric values that live on the UI thread
/// and can be driven by gestures, animations, or other UI-thread
/// sources. PHP never participates per-frame — it only seeds initial
/// values and consumes discrete callbacks (`@drag-end` etc).
///
/// Each value is keyed by an integer ID assigned by the PHP
/// `SharedValue` class. The wire format encodes references as
/// `__sv:{id}` strings (optionally with a formula chain). Readers
/// parse the string, look up the base value, and apply the formula
/// to derive the per-frame value.
///
/// Each value is observed on its own: a view that reads one in its body
/// draws again when that one changes, and no other view does. Still an
/// `ObservableObject`, which never announces anything, so that plugins that
/// hold it as an `@ObservedObject` keep compiling. Main thread only.
final class SharedValueStore: ObservableObject {
    static let shared = SharedValueStore()

    @Observable
    fileprivate final class Cell {
        /// nil until something gives the value a number.
        var value: CGFloat?
    }

    private var cells: [Int: Cell] = [:]

    private init() {}

    /// Every value that has a number. A view that reads this in its body
    /// observes all of them.
    var values: [Int: CGFloat] {
        cells.compactMapValues(\.value)
    }

    func value(for id: Int) -> CGFloat {
        current(id) ?? 0
    }

    /// nil for an id nothing has given a number yet.
    func current(_ id: Int) -> CGFloat? {
        cell(id).value
    }

    /// Take the value over: a motion PHP started on it ends.
    func set(_ value: CGFloat, for id: Int) {
        SharedValueAnimator.shared.stop(id)
        write(value, for: id)
    }

    /// How many motions PHP has started on the value, jumps included. An
    /// animation of a renderer's own, such as a drag settling after the
    /// finger lifted, gives way once this is no longer what it was when it
    /// began: its next `set` would end PHP's motion.
    func motionCount(for id: Int) -> Int {
        SharedValueAnimator.shared.counts[id] ?? 0
    }

    /// `set` for the animator itself.
    func write(_ value: CGFloat, for id: Int) {
        let cell = cell(id)
        if cell.value != value {
            cell.value = value
        }
    }

    /// Made on the first read, so a view that reads an id before it has a
    /// number is drawn again once it gets one.
    private func cell(_ id: Int) -> Cell {
        if let cell = cells[id] { return cell }
        let cell = Cell()
        cells[id] = cell
        return cell
    }

    /// Give a value its number when a renderer mounts, without ending a
    /// motion that PHP started on it first.
    func seed(_ value: CGFloat, for id: Int) {
        write(value, for: id)
    }

    /// Parse a wire-encoded shared-value reference and evaluate it
    /// against the current store. Returns `nil` if the string is not
    /// a `__sv:` reference.
    ///
    /// `initial` is returned as-is when the store has no entry for the
    /// id yet — callers pass the literal snapshot PHP wrote alongside the
    /// binding, so a wire-fresh id (e.g. right after a re-render minted a
    /// new SharedValue) renders at its initial value instead of
    /// collapsing to 0 until a gesture seeds it. That snapshot is
    /// `SharedValue::value()`, which has already run the formula chain,
    /// so the chain is not applied to it a second time.
    ///
    /// Examples:
    ///   `__sv:42`                              → values[42]
    ///   `__sv:42|interp:0,200:1,0`             → linear-map values[42] from [0,200] to [1,0]
    ///   `__sv:42|interp:0,200:1,0|clamp:0,1`   → chained
    func evaluate(_ ref: String, initial: CGFloat = 0) -> CGFloat? {
        guard ref.hasPrefix("__sv:") else { return nil }
        let parts = ref.split(separator: "|").map { String($0) }
        guard let first = parts.first else { return nil }

        let idStr = String(first.dropFirst(5))  // strip "__sv:"
        guard let id = Int(idStr) else { return nil }
        guard var v = current(id) else { return initial }

        for step in parts.dropFirst() {
            let segments = step.split(separator: ":").map { String($0) }
            guard let op = segments.first else { continue }
            let args = Array(segments.dropFirst())

            switch op {
            case "interp":
                guard args.count == 2 else { continue }
                let input = args[0].split(separator: ",").compactMap { Double($0) }
                let output = args[1].split(separator: ",").compactMap { Double($0) }
                guard input.count >= 2, input.count == output.count else { continue }
                v = CGFloat(interp(Double(v), input: input, output: output))
            case "clamp":
                guard args.count == 1 else { continue }
                let bounds = args[0].split(separator: ",").compactMap { Double($0) }
                guard bounds.count == 2 else { continue }
                v = max(CGFloat(bounds[0]), min(CGFloat(bounds[1]), v))
            case "mul":
                guard args.count == 1, let by = Double(args[0]) else { continue }
                v = v * CGFloat(by)
            case "add":
                guard args.count == 1, let by = Double(args[0]) else { continue }
                v = v + CGFloat(by)
            default:
                break
            }
        }

        return v
    }

    /// Any number of stops, which PHP sends in rising order.
    private func interp(_ v: Double, input: [Double], output: [Double]) -> Double {
        if v <= input[0] { return output[0] }
        for i in 1..<input.count where v <= input[i] {
            let t = (v - input[i - 1]) / (input[i] - input[i - 1])

            return output[i - 1] + t * (output[i] - output[i - 1])
        }

        return output[output.count - 1]
    }
}
