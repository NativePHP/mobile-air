import CoreMotion
import UIKit

/// Drives the values that belong to the device: the keyboard, the tilt, the
/// clock and the sensors (`SharedValue::keyboard()`, `tiltX()`, `tiltY()`,
/// `clock()` and `sensor()` in PHP). Each starts with the first view that
/// reads one. Main thread only.
///
/// Android twin: `ui/nativerender/SharedValueSources.kt`.
final class SharedValueSources {
    static let shared = SharedValueSources()

    static let keyboard = -1
    static let tiltX = -2
    static let tiltY = -3
    static let clock = -4
    /// The first axis of the first sensor. Each sensor has the next three.
    static let firstSensor = -10
    static let lastSensor = -24

    private lazy var keyboardTracker = KeyboardTracker()
    private lazy var motionTracker = MotionTracker()
    private lazy var clockTracker = ClockTracker()

    /// A view reads the value now, so it has to be kept up to date. Called
    /// while views are drawn, so nothing is written before that is done.
    func isRead(_ id: Int) {
        switch id {
        case Self.keyboard: keyboardTracker.start()
        case Self.tiltX, Self.tiltY: motionTracker.isRead(.tilt)
        case Self.clock: clockTracker.isRead()
        case Self.lastSensor...Self.firstSensor:
            if let sensor = MotionTracker.Reading(rawValue: (Self.firstSensor - id) / 3) { motionTracker.isRead(sensor) }
        default: break
        }
    }
}

// Inside the type that uses them: a plugin's code is built into the same
// module, where a type of its own with the same name would clash.
private extension SharedValueSources {
    /// Follows the top edge of the keyboard with a view that is laid out against
    /// it, which also moves along while a finger drags the keyboard down.
    final class KeyboardTracker: NSObject {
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

    /// Counts the seconds while views follow the clock.
    final class ClockTracker: NSObject {
        private var link: CADisplayLink?
        private var isUnread = Unread()
        private var elapsed: TimeInterval = 0
        private var last: TimeInterval?

        func isRead() {
            isUnread.isRead()
            guard link == nil, !UIAccessibility.isReduceMotionEnabled else { return }

            let link = CADisplayLink(target: self, selector: #selector(frame))
            link.preferredFrameRateRange = CAFrameRateRange(minimum: 60, maximum: 120, preferred: 120)
            link.add(to: .main, forMode: .common)
            self.link = link
            last = nil
        }

        @objc private func frame(_ link: CADisplayLink) {
            let now = link.targetTimestamp
            // An app that was away goes on where it left off.
            elapsed += min(max(now - (last ?? now), 0), 0.1)
            last = now

            isUnread.written(at: now)
            SharedValueStore.shared.write(CGFloat(elapsed), for: SharedValueSources.clock)

            if isUnread.isAbandoned(at: now) || UIAccessibility.isReduceMotionEnabled {
                link.invalidate()
                self.link = nil
            }
        }
    }

    /// Whether anything still shows a value. A view that does reads it again
    /// after each change; once none has for a while, none is left.
    struct Unread {
        private static let patience: TimeInterval = 2

        /// When the first change was written that no view has read.
        private var since: TimeInterval?

        mutating func isRead() { since = nil }
        mutating func written(at time: TimeInterval) { since = since ?? time }
        func isAbandoned(at time: TimeInterval) -> Bool { since.map { time - $0 > Self.patience } ?? false }
    }

    /// Runs the motion sensors while views follow what they read.
    final class MotionTracker {
        /// The sensors in the order of their ids, then the tilt.
        enum Reading: Int, CaseIterable {
            case accelerometer, gyroscope, gravity, magneticField, rotation, tilt
        }

        private static let g = 9.80665

        private let manager = CMMotionManager()
        private var starting = false
        /// What views follow now.
        private var followed: [Reading: Unread] = [:]
        private var seen: Set<Reading> = []
        private var last: [Int: Double] = [:]

        func isRead(_ reading: Reading) {
            if followed[reading] != nil {
                followed[reading] = Unread()
                return
            }
            guard manager.isDeviceMotionAvailable else { return }
            // Under Reduce Motion the first reading is where it stays.
            if seen.contains(reading), UIAccessibility.isReduceMotionEnabled { return }

            followed[reading] = Unread()
            guard !starting else { return }
            starting = true
            DispatchQueue.main.async { self.start() }
        }

        private func start() {
            starting = false
            // The magnetometer only runs along when something asks for it.
            let frame: CMAttitudeReferenceFrame = followed[.magneticField] == nil ? .xArbitraryZVertical : .xArbitraryCorrectedZVertical
            if manager.isDeviceMotionActive {
                if manager.attitudeReferenceFrame == frame { return }
                manager.stopDeviceMotionUpdates()
            }

            manager.deviceMotionUpdateInterval = 1 / 60
            manager.startDeviceMotionUpdates(using: frame, to: .main) { [weak self] motion, _ in
                if let self, let motion { self.update(motion) }
            }
        }

        private func update(_ motion: CMDeviceMotion) {
            let now = ProcessInfo.processInfo.systemUptime

            for reading in Reading.allCases where followed[reading] != nil {
                write(reading, motion, at: now)
                seen.insert(reading)

                if followed[reading]?.isAbandoned(at: now) == true || UIAccessibility.isReduceMotionEnabled {
                    followed[reading] = nil
                }
            }
            if followed.isEmpty { manager.stopDeviceMotionUpdates() }
        }

        private func write(_ reading: Reading, _ motion: CMDeviceMotion, at now: TimeInterval) {
            if reading == .tilt {
                let tilt = SharedValueTilt(upX: -motion.gravity.x, upY: -motion.gravity.y, quarterTurns: Self.quarterTurns)
                write(tilt.x, to: SharedValueSources.tiltX, for: reading, at: now)
                write(tilt.y, to: SharedValueSources.tiltY, for: reading, at: now)
                return
            }

            for (axis, number) in Self.numbers(reading, motion).enumerated() {
                // So that a device lying still draws nothing.
                let rounded = (number * 100).rounded() / 100 + 0
                write(rounded, to: SharedValueSources.firstSensor - 3 * reading.rawValue - axis, for: reading, at: now)
            }
        }

        private func write(_ number: Double, to id: Int, for reading: Reading, at now: TimeInterval) {
            guard last[id] != number else { return }
            last[id] = number
            followed[reading]?.written(at: now)
            SharedValueStore.shared.write(CGFloat(number), for: id)
        }

        private static func numbers(_ reading: Reading, _ motion: CMDeviceMotion) -> [Double] {
            let degrees = 180 / Double.pi
            switch reading {
            case .accelerometer:
                // Core Motion counts what the device feels, which is the other way.
                let felt = motion.userAcceleration
                return [-felt.x * g, -felt.y * g, -felt.z * g]
            case .gyroscope:
                return [motion.rotationRate.x * degrees, motion.rotationRate.y * degrees, motion.rotationRate.z * degrees]
            case .gravity:
                return [motion.gravity.x * g, motion.gravity.y * g, motion.gravity.z * g]
            case .magneticField:
                let field = motion.magneticField.field
                return [field.x, field.y, field.z]
            case .rotation:
                return [motion.attitude.yaw * degrees, motion.attitude.pitch * degrees, motion.attitude.roll * degrees]
            case .tilt:
                return []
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
}
