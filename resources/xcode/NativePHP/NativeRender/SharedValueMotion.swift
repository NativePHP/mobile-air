import Foundation

/// A motion as PHP describes it (`Native\Mobile\Edge\Motion`): steps played
/// in order, for a number of rounds.
///
/// Android twin: `ui/nativerender/SharedValueMotion.kt`. Keep the two in
/// step, so a motion looks the same on both.
struct SharedValueMotion: Equatable {
    enum Step: Equatable {
        /// Seconds, and the control points of a cubic-bezier.
        case timing(to: Double, duration: Double, curve: [Double])
        /// Without a velocity it carries on at the speed the value has.
        case spring(to: Double, stiffness: Double, damping: Double, mass: Double, velocity: Double?)
        case wait(duration: Double)

        var target: Double? {
            switch self {
            case .timing(let to, _, _), .spring(let to, _, _, _, _): return to
            case .wait: return nil
            }
        }

        var takesTime: Bool {
            switch self {
            case .timing(_, let duration, _), .wait(let duration): return duration > 0
            case .spring: return true
            }
        }

        func heading(for target: Double) -> Step {
            switch self {
            case .timing(_, let duration, let curve):
                return .timing(to: target, duration: duration, curve: curve)
            case .spring(_, let stiffness, let damping, let mass, let velocity):
                return .spring(to: target, stiffness: stiffness, damping: damping, mass: mass, velocity: velocity)
            case .wait:
                return self
            }
        }
    }

    static let maxSteps = 64

    let steps: [Step]
    /// nil repeats forever.
    let times: Int?
    let reverse: Bool
    /// Seconds before the first round.
    let wait: Double

    /// nil for anything PHP's `Motion` wouldn't have sent. Script in a web
    /// view can call the bridge too, so the numbers are checked again here.
    init?(parameters: [String: Any]) {
        guard let raw = parameters["steps"] as? [[String: Any]],
              !raw.isEmpty, raw.count <= Self.maxSteps else { return nil }

        var steps: [Step] = []
        for item in raw {
            guard let step = Self.step(item) else { return nil }
            steps.append(step)
        }

        let times = (parameters["times"] as? NSNumber)?.intValue ?? 1
        guard times >= 0, times == 1 || steps.contains(where: \.takesTime) else { return nil }

        let wait = Self.number(parameters["wait"]) ?? 0
        guard wait >= 0 else { return nil }

        self.steps = steps
        self.times = times == 0 ? nil : times
        self.reverse = parameters["reverse"] as? Bool ?? false
        self.wait = wait / 1000
    }

    /// Where Reduce Motion puts a value that starts at `start`: where the
    /// motion ends, or where it is for one that never does.
    func restingPoint(from start: Double) -> Double {
        guard let times, !(reverse && times % 2 == 0) else { return start }
        return steps.last(where: { $0.target != nil })?.target ?? start
    }

    static func number(_ value: Any?) -> Double? {
        guard let number = (value as? NSNumber)?.doubleValue, number.isFinite else { return nil }
        return number
    }

    private static func step(_ raw: [String: Any]) -> Step? {
        switch raw["kind"] as? String {
        case "timing":
            guard let to = number(raw["to"]), let ms = number(raw["ms"]), ms >= 0,
                  let points = raw["curve"] as? [Any] else { return nil }
            let curve = points.compactMap(number)
            guard curve.count == 4, points.count == 4,
                  (0...1).contains(curve[0]), (0...1).contains(curve[2]) else { return nil }
            return .timing(to: to, duration: ms / 1000, curve: curve)
        case "spring":
            guard let to = number(raw["to"]),
                  let stiffness = number(raw["stiffness"]), stiffness > 0,
                  let damping = number(raw["damping"]), damping > 0,
                  let mass = number(raw["mass"]), mass > 0 else { return nil }
            return .spring(to: to, stiffness: stiffness, damping: damping, mass: mass, velocity: number(raw["velocity"]))
        case "wait":
            guard let ms = number(raw["ms"]), ms >= 0 else { return nil }
            return .wait(duration: ms / 1000)
        default:
            return nil
        }
    }
}

/// One motion being played. Knows nothing about clocks or views: whoever
/// drives it says how much time went by.
struct SharedValueRun {
    private(set) var value: Double
    /// Units per second.
    private(set) var velocity: Double

    private let motion: SharedValueMotion
    private let start: Double
    private var steps: [SharedValueMotion.Step]
    private var waiting: Double
    private var backwards = false
    private var roundsDone = 0
    private var index = 0
    private var stepStart: Double
    private var stepVelocity: Double
    private var elapsed: Double = 0

    /// Steps one `advance` may finish. A slow frame can cover many short
    /// ones, and time over this is dropped rather than caught up with.
    private static let stepsPerAdvance = 1024

    init(_ motion: SharedValueMotion, from start: Double, velocity: Double = 0) {
        self.motion = motion
        self.start = start
        self.steps = motion.steps
        self.waiting = motion.wait
        self.value = start
        self.velocity = velocity
        self.stepStart = start
        self.stepVelocity = velocity
    }

    /// Play `seconds` more. True once the motion has ended.
    mutating func advance(by seconds: Double) -> Bool {
        var seconds = seconds

        if waiting > 0 {
            guard seconds >= waiting else {
                waiting -= seconds
                velocity = 0
                return false
            }
            seconds -= waiting
            waiting = 0
            velocity = 0
            stepVelocity = 0
        }

        elapsed += seconds

        for _ in 0..<Self.stepsPerAdvance {
            guard let left = playStep() else { return false }

            index += 1
            if index == steps.count {
                roundsDone += 1
                if let times = motion.times, roundsDone >= times { return true }
                startRound()
            }

            stepStart = value
            stepVelocity = velocity
            elapsed = left
        }

        elapsed = 0
        return false
    }

    /// Place the value `elapsed` into the current step. Returns the time
    /// left over once the step is done, nil while it isn't.
    private mutating func playStep() -> Double? {
        switch steps[index] {
        case .wait(let duration):
            velocity = 0
            return elapsed >= duration ? elapsed - duration : nil

        case .timing(let to, let duration, let curve):
            let distance = to - stepStart
            guard elapsed < duration else {
                value = to
                velocity = duration > 0 ? distance * CubicBezier.slope(curve, at: 1) / duration : 0
                return elapsed - duration
            }
            let progress = elapsed / duration
            value = stepStart + distance * CubicBezier.value(curve, at: progress)
            velocity = distance * CubicBezier.slope(curve, at: progress) / duration
            return nil

        case .spring(let to, let stiffness, let damping, let mass, let velocity):
            let v0 = velocity ?? stepVelocity
            let state = Spring.state(
                offset: stepStart - to, velocity: v0,
                stiffness: stiffness, damping: damping, mass: mass, at: elapsed
            )
            guard state.settled else {
                value = to + state.offset
                self.velocity = state.velocity
                return nil
            }
            value = to
            self.velocity = 0
            return 0
        }
    }

    private mutating func startRound() {
        index = 0

        guard motion.reverse else {
            value = start
            velocity = 0
            return
        }

        backwards.toggle()
        steps = backwards ? reversedSteps() : motion.steps
    }

    /// The same steps from the last to the first, each back to where it
    /// began.
    private func reversedSteps() -> [SharedValueMotion.Step] {
        var point = start
        var back: [SharedValueMotion.Step] = []
        for step in motion.steps {
            back.insert(step.heading(for: point), at: 0)
            point = step.target ?? point
        }
        return back
    }
}

/// A damped spring, solved rather than stepped, so it is the same at any
/// frame rate.
private enum Spring {
    static func state(
        offset x0: Double, velocity v0: Double,
        stiffness: Double, damping: Double, mass: Double, at t: Double
    ) -> (offset: Double, velocity: Double, settled: Bool) {
        let a = damping / (2 * mass)
        let w = (stiffness / mass).squareRoot()
        let x: Double
        let v: Double

        if abs(a - w) < w * 1e-6 {
            let c = v0 + a * x0
            let e = exp(-a * t)
            x = e * (x0 + c * t)
            v = e * (c - a * (x0 + c * t))
        } else if a < w {
            let b = (w * w - a * a).squareRoot()
            let c = (v0 + a * x0) / b
            let e = exp(-a * t)
            x = e * (x0 * cos(b * t) + c * sin(b * t))
            v = -a * x + e * b * (c * cos(b * t) - x0 * sin(b * t))
        } else {
            let b = (a * a - w * w).squareRoot()
            let r1 = -a + b
            let r2 = -a - b
            let c1 = (v0 - r2 * x0) / (r1 - r2)
            let c2 = x0 - c1
            x = c1 * exp(r1 * t) + c2 * exp(r2 * t)
            v = c1 * r1 * exp(r1 * t) + c2 * r2 * exp(r2 * t)
        }

        // Done within a thousandth of the way it had to go, and slow enough
        // not to leave that again.
        let rest = max(abs(x0), abs(v0) / w) * 0.001
        return (x, v, abs(x) <= rest && abs(v) <= rest * w)
    }
}

/// CSS `cubic-bezier()`: `curve` is x1, y1, x2, y2.
private enum CubicBezier {
    static func value(_ curve: [Double], at x: Double) -> Double {
        if x <= 0 { return 0 }
        if x >= 1 { return 1 }
        return point(curve[1], curve[3], solve(curve, x))
    }

    /// How fast `value` changes at `x`, as a fraction of the whole way per
    /// whole duration.
    static func slope(_ curve: [Double], at x: Double) -> Double {
        let step = 0.001
        let low = max(0, x - step)
        let high = min(1, low + step)
        return (value(curve, at: high) - value(curve, at: low)) / (high - low)
    }

    /// x only ever rises along the curve, so halving always finds it.
    private static func solve(_ curve: [Double], _ x: Double) -> Double {
        var low = 0.0
        var high = 1.0
        for _ in 0..<30 {
            let middle = (low + high) / 2
            if point(curve[0], curve[2], middle) < x { low = middle } else { high = middle }
        }
        return (low + high) / 2
    }

    private static func point(_ p1: Double, _ p2: Double, _ t: Double) -> Double {
        let u = 1 - t
        return 3 * u * u * t * p1 + 3 * u * t * t * p2 + t * t * t
    }
}
