import QuartzCore
import UIKit

/// Plays the motions PHP starts on shared values (`SharedValue.Animate`),
/// one step per screen refresh. Main thread only.
///
/// Anything else that writes a value through `SharedValueStore.set`, such as
/// a finger on a gesture area, takes it over and ends its motion.
///
/// Android twin: `ui/nativerender/SharedValueAnimator.kt`.
final class SharedValueAnimator: NSObject {
    static let shared = SharedValueAnimator()

    /// The most one frame moves a motion on. After a hang, or time in the
    /// background, it carries on from where it was.
    private static let longestFrame: CFTimeInterval = 0.25

    private var runs: [Int: SharedValueRun] = [:]
    /// See `SharedValueStore.motionCount(for:)`.
    private(set) var counts: [Int: Int] = [:]
    private var link: CADisplayLink?
    private var lastFrame: CFTimeInterval?

    /// `from` moves the value first. `initial` is only for one the store
    /// hasn't seen.
    func animate(_ id: Int, _ motion: SharedValueMotion, from: Double?, initial: Double) {
        counts[id, default: 0] += 1

        let store = SharedValueStore.shared
        let start = from ?? store.current(id).map(Double.init) ?? initial

        if UIAccessibility.isReduceMotionEnabled {
            runs[id] = nil
            store.write(CGFloat(motion.restingPoint(from: start)), for: id)
            return
        }

        // A jump needs no frame, and lands with the elements PHP publishes
        // along with it.
        var run = SharedValueRun(motion, from: start, velocity: from == nil ? runs[id]?.velocity ?? 0 : 0)
        let ended = run.advance(by: 0)
        runs[id] = ended ? nil : run
        store.write(CGFloat(run.value), for: id)

        if !ended { startLink() }
    }

    func stop(_ id: Int) {
        runs[id] = nil
    }

    @objc private func frame(_ link: CADisplayLink) {
        let seconds = link.timestamp - (lastFrame ?? link.timestamp - link.duration)
        lastFrame = link.timestamp

        for (id, var run) in runs {
            let ended = run.advance(by: min(max(seconds, 0), Self.longestFrame))
            runs[id] = ended ? nil : run
            SharedValueStore.shared.write(CGFloat(run.value), for: id)
        }

        if runs.isEmpty { stopLink() }
    }

    private func startLink() {
        guard link == nil else { return }
        let link = CADisplayLink(target: self, selector: #selector(frame))
        // Asks for the full rate of a 120 Hz screen, which otherwise runs a
        // display link at 60.
        link.preferredFrameRateRange = CAFrameRateRange(minimum: 60, maximum: 120, preferred: 120)
        link.add(to: .main, forMode: .common)
        self.link = link
    }

    private func stopLink() {
        link?.invalidate()
        link = nil
        lastFrame = nil
    }
}
