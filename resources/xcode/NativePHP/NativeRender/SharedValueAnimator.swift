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
    /// What PHP waits for on a value: sent back once its motion has ended,
    /// and dropped when something else takes the value over.
    private var tokens: [Int: String] = [:]
    /// How fast something else is moving a value, for a motion that takes
    /// over from it.
    private var speeds: [Int: SharedValueSpeed] = [:]
    private var link: CADisplayLink?
    private var lastFrame: CFTimeInterval?

    /// `from` moves the value first. `initial` is only for one the store
    /// hasn't seen. With a `token`, PHP hears of it when the motion ends.
    func animate(_ id: Int, _ motion: SharedValueMotion, from: Double?, initial: Double, token: String? = nil) {
        counts[id, default: 0] += 1
        tokens[id] = token

        let store = SharedValueStore.shared
        let start = from ?? store.current(id).map(Double.init) ?? initial
        let velocity = from == nil ? runs[id]?.velocity ?? speeds[id]?.current(at: CACurrentMediaTime()) ?? 0 : 0
        speeds[id] = nil

        if !motion.essential, UIAccessibility.isReduceMotionEnabled {
            runs[id] = nil
            store.write(CGFloat(motion.restingPoint(from: start, velocity: velocity)), for: id)
            finish(id)
            return
        }

        // A jump needs no frame, and lands with the elements PHP publishes
        // along with it.
        var run = SharedValueRun(motion, from: start, velocity: velocity)
        let ended = run.advance(by: 0)
        runs[id] = ended ? nil : run
        store.write(CGFloat(run.value), for: id)

        if ended { finish(id) } else { startLink() }
    }

    func stop(_ id: Int) {
        runs[id] = nil
        tokens[id] = nil
    }

    /// Something else wrote the value, which ends its motion.
    func takenOver(_ id: Int, at value: CGFloat) {
        stop(id)
        let now = CACurrentMediaTime()
        speeds[id, default: SharedValueSpeed(Double(value), at: now)].moved(to: Double(value), at: now)
    }

    private func finish(_ id: Int) {
        guard let token = tokens.removeValue(forKey: id) else { return }
        NativeElementBridge.sendNativeEvent(
            eventName: "__sharedValueFinished",
            payloadJson: bridgeJsonString(["token": token])
        )
    }

    @objc private func frame(_ link: CADisplayLink) {
        let seconds = link.timestamp - (lastFrame ?? link.timestamp - link.duration)
        lastFrame = link.timestamp

        for (id, var run) in runs {
            let ended = run.advance(by: min(max(seconds, 0), Self.longestFrame))
            runs[id] = ended ? nil : run
            SharedValueStore.shared.write(CGFloat(run.value), for: id)
            if ended { finish(id) }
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
