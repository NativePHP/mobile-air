import CoreMotion
import UIKit

/// Drives the values that belong to the device: the keyboard and the tilt
/// (`SharedValue::keyboard()`, `tiltX()` and `tiltY()` in PHP). Each starts
/// with the first view that reads one. Main thread only.
///
/// Android twin: `ui/nativerender/SharedValueSources.kt`.
final class SharedValueSources {
    static let shared = SharedValueSources()

    static let keyboard = -1
    static let tiltX = -2
    static let tiltY = -3

    private lazy var keyboardTracker = KeyboardTracker()
    private lazy var tiltTracker = TiltTracker()

    /// A view reads the value now, so it has to be kept up to date. Called
    /// while views are drawn, so nothing is written before that is done.
    func isRead(_ id: Int) {
        switch id {
        case Self.keyboard: keyboardTracker.start()
        case Self.tiltX, Self.tiltY: tiltTracker.isRead()
        default: break
        }
    }
}

/// Follows the top edge of the keyboard with a view that is laid out against
/// it, which also moves along while a finger drags the keyboard down.
private final class KeyboardTracker: NSObject {
    private let container = UIView()
    private let edge = UIView()
    private var started = false
    private var link: CADisplayLink?
    /// Frames in a row the keyboard has been hidden.
    private var hiddenFrames = 0

    func start() {
        guard !started else { return }
        started = true

        container.isUserInteractionEnabled = false
        container.backgroundColor = .clear
        container.keyboardLayoutGuide.usesBottomSafeArea = false
        edge.isHidden = true
        edge.translatesAutoresizingMaskIntoConstraints = false
        container.addSubview(edge)
        NSLayoutConstraint.activate([
            edge.leadingAnchor.constraint(equalTo: container.leadingAnchor),
            edge.widthAnchor.constraint(equalToConstant: 1),
            edge.heightAnchor.constraint(equalToConstant: 1),
            edge.topAnchor.constraint(equalTo: container.keyboardLayoutGuide.topAnchor),
        ])

        NotificationCenter.default.addObserver(
            self, selector: #selector(follow), name: UIResponder.keyboardWillChangeFrameNotification, object: nil
        )

        DispatchQueue.main.async { self.follow() }
    }

    @objc private func follow() {
        guard let window = UIApplication.shared.connectedScenes
            .compactMap({ ($0 as? UIWindowScene)?.keyWindow }).first else { return }

        if container.superview !== window {
            container.frame = window.bounds
            container.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            window.insertSubview(container, at: 0)
            container.layoutIfNeeded()
        }

        hiddenFrames = 0
        guard link == nil else { return }
        let link = CADisplayLink(target: self, selector: #selector(frame))
        link.preferredFrameRateRange = CAFrameRateRange(minimum: 60, maximum: 120, preferred: 120)
        link.add(to: .main, forMode: .common)
        self.link = link
    }

    @objc private func frame() {
        let top = (edge.layer.presentation() ?? edge.layer).frame.minY
        let height = max(0, container.bounds.height - top)
        SharedValueStore.shared.write(height, for: SharedValueSources.keyboard)

        // A keyboard that opens starts from hidden, so only one that stays
        // hidden is done.
        hiddenFrames = height == 0 ? hiddenFrames + 1 : 0
        if hiddenFrames > 60 {
            link?.invalidate()
            link = nil
        }
    }
}

/// Runs the motion sensor while views follow the tilt. A view that does
/// reads the value again after each change; once none has for a while, no
/// view is showing it anymore.
private final class TiltTracker {
    private static let patience: TimeInterval = 2

    private let manager = CMMotionManager()
    private var starting = false
    /// When the first change was written that no view has read.
    private var unreadSince: TimeInterval?
    private var last: SharedValueTilt?

    func isRead() {
        unreadSince = nil
        guard !starting, !manager.isDeviceMotionActive, manager.isDeviceMotionAvailable else { return }
        if last != nil, UIAccessibility.isReduceMotionEnabled { return }

        starting = true
        DispatchQueue.main.async { self.start() }
    }

    private func start() {
        starting = false
        manager.deviceMotionUpdateInterval = 1 / 60
        manager.startDeviceMotionUpdates(to: .main) { [weak self] motion, _ in
            guard let self, let gravity = motion?.gravity else { return }
            self.update(SharedValueTilt(upX: -gravity.x, upY: -gravity.y, quarterTurns: Self.quarterTurns))
        }
    }

    private func update(_ tilt: SharedValueTilt) {
        let now = ProcessInfo.processInfo.systemUptime

        if tilt != last {
            last = tilt
            unreadSince = unreadSince ?? now
            SharedValueStore.shared.write(CGFloat(tilt.x), for: SharedValueSources.tiltX)
            SharedValueStore.shared.write(CGFloat(tilt.y), for: SharedValueSources.tiltY)
        }

        // Under Reduce Motion the first reading is where it stays.
        let isUnread = unreadSince.map { now - $0 > Self.patience } ?? false
        if isUnread || UIAccessibility.isReduceMotionEnabled {
            manager.stopDeviceMotionUpdates()
        }
    }

    private static var quarterTurns: Int {
        let scene = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first
        switch scene?.interfaceOrientation {
        // Named after the side the home button is on.
        case .landscapeRight: return 1
        case .portraitUpsideDown: return 2
        case .landscapeLeft: return 3
        default: return 0
        }
    }
}
