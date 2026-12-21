import Observation
import SwiftUI

/// Per-process registry of numeric values that live on the UI thread
/// and can be driven by gestures, animations, or other UI-thread
/// sources. PHP never participates per-frame — it only seeds initial
/// values and consumes discrete callbacks (`@drag-end` etc).
///
/// Each value is keyed by an integer ID assigned by the PHP
/// `SharedValue` class. The wire format encodes references as
/// `__sv:{id}` strings (optionally with a formula, see
/// `SharedValueFormula`), which readers have the store work out.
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
        SharedValueAnimator.shared.takenOver(id, at: value)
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

    /// Work out a wire-encoded shared-value reference (see
    /// `SharedValueFormula`) with the current values. Returns `nil` if the
    /// string is not a `__sv:` reference.
    ///
    /// `initial` is returned as-is when the store has no entry for the
    /// id yet — callers pass the literal snapshot PHP wrote alongside the
    /// binding, so a wire-fresh id (e.g. right after a re-render minted a
    /// new SharedValue) renders at its initial value instead of
    /// collapsing to 0 until a gesture seeds it. That snapshot is
    /// `SharedValue::value()`, which has already run the formula chain,
    /// so the chain is not applied to it a second time.
    func evaluate(_ ref: String, initial: CGFloat = 0) -> CGFloat? {
        guard let formula = formula(ref) else { return nil }
        return formula.value(number).map { CGFloat($0) } ?? initial
    }

    /// The value bound to a prop, or nil when nothing is. `initial` is for a
    /// value without a number; by default PHP's snapshot in the prop itself.
    func bound(_ prop: String, in props: GenericProps, initial: CGFloat? = nil) -> CGFloat? {
        let ref = props.getString("\(prop)_sv", default: "")
        guard !ref.isEmpty else { return nil }
        return evaluate(ref, initial: initial ?? CGFloat(props.getFloat(prop, default: 0)))
    }

    /// The colour bound to a prop as ARGB, or nil when nothing is.
    func boundColor(_ prop: String, in props: GenericProps, initial: Int) -> Int? {
        let ref = props.getString("\(prop)_sv", default: "")
        guard !ref.isEmpty, let formula = formula(ref) else { return nil }
        return formula.color(number).map { Int($0) } ?? initial
    }

    private func number(_ id: Int) -> Double? {
        if id < 0 { SharedValueSources.shared.isRead(id) }
        return current(id).map { Double($0) }
    }

    /// Parsed references, as each is worked out on every frame. Emptied when
    /// full: values made in `render()` bring new ids with every publish.
    private var formulas: [String: SharedValueFormula] = [:]

    private func formula(_ ref: String) -> SharedValueFormula? {
        if let formula = formulas[ref] { return formula }
        guard let formula = SharedValueFormula(ref) else { return nil }
        if formulas.count >= 512 { formulas.removeAll(keepingCapacity: true) }
        formulas[ref] = formula
        return formula
    }
}
