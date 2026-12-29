import Foundation

/// A motion as PHP describes it (`Native\Mobile\Edge\Motion`): steps played
/// in order, for a number of rounds.
///
/// Android twin: `ui/nativerender/SharedValueMotion.kt`. Keep the two in
/// step, so a motion looks the same on both.
struct SharedValueMotion: Equatable {
    enum Step: Equatable {
        /// Seconds.
        case timing(to: Double, duration: Double, easing: SharedValueEasing)
        /// Without a velocity it carries on at the speed the value has.
        /// Without `overshoot` it ends the moment it gets to its target.
        case spring(to: Double, stiffness: Double, damping: Double, mass: Double, velocity: Double?, overshoot: Bool)
        /// Slows down from a speed, by default the one the value has. `rate`
        /// is how much of it goes per second, as the exponent of e. With a
        /// `rubberBand` it runs past its limits and springs back to them.
        case decay(velocity: Double?, rate: Double, min: Double?, max: Double?, rubberBand: Bool)
        case wait(duration: Double)

        /// nil for a step that isn't given where to end.
        var target: Double? {
            switch self {
            case .timing(let to, _, _), .spring(let to, _, _, _, _, _): return to
            case .decay, .wait: return nil
            }
        }

        var takesTime: Bool {
            switch self {
            case .timing(_, let duration, _), .wait(let duration): return duration > 0
            case .spring, .decay: return true
            }
        }

        func heading(for target: Double) -> Step {
            switch self {
            case .timing(_, let duration, let easing):
                return .timing(to: target, duration: duration, easing: easing)
            case .spring(_, let stiffness, let damping, let mass, let velocity, let overshoot):
                return .spring(to: target, stiffness: stiffness, damping: damping, mass: mass, velocity: velocity, overshoot: overshoot)
            case .decay, .wait:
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
    /// Plays under Reduce Motion too.
    let essential: Bool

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

        // Nothing says where a decay began, so it can't play back to there.
        let reverse = parameters["reverse"] as? Bool ?? false
        guard !reverse || !steps.contains(where: { if case .decay = $0 { true } else { false } }) else { return nil }

        self.steps = steps
        self.times = times == 0 ? nil : times
        self.reverse = reverse
        self.wait = wait / 1000
        self.essential = parameters["essential"] as? Bool ?? false
    }

    /// Where Reduce Motion puts a value that starts at `start`: where the
    /// motion ends, or where it is for one that never does.
    func restingPoint(from start: Double, velocity: Double = 0) -> Double {
        guard let times, !(reverse && times % 2 == 0) else { return start }
        var point = start
        for (index, step) in steps.enumerated() {
            if case .decay(let own, let rate, let min, let max, _) = step {
                point = Decay.end(from: point, velocity: own ?? (index == 0 && wait == 0 ? velocity : 0), rate: rate, min: min, max: max)
            } else {
                point = step.target ?? point
            }
        }
        return point
    }

    static func number(_ value: Any?) -> Double? {
        guard let number = (value as? NSNumber)?.doubleValue, number.isFinite else { return nil }
        return number
    }

    private static func step(_ raw: [String: Any]) -> Step? {
        switch raw["kind"] as? String {
        case "timing":
            guard let to = number(raw["to"]), let ms = number(raw["ms"]), ms >= 0,
                  let easing = SharedValueEasing(raw) else { return nil }
            return .timing(to: to, duration: ms / 1000, easing: easing)
        case "spring":
            guard let to = number(raw["to"]),
                  let stiffness = number(raw["stiffness"]), stiffness > 0,
                  let damping = number(raw["damping"]), damping > 0,
                  let mass = number(raw["mass"]), mass > 0 else { return nil }
            return .spring(to: to, stiffness: stiffness, damping: damping, mass: mass, velocity: number(raw["velocity"]), overshoot: raw["overshoot"] as? Bool ?? true)
        case "decay":
            guard let deceleration = number(raw["deceleration"]), deceleration > 0, deceleration < 1 else { return nil }
            let min = number(raw["min"])
            let max = number(raw["max"])
            if let min, let max, min > max { return nil }
            return .decay(velocity: number(raw["velocity"]), rate: -1000 * log(deceleration), min: min, max: max, rubberBand: raw["rubberBand"] as? Bool ?? false)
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

        case .timing(let to, let duration, let easing):
            let distance = to - stepStart
            guard elapsed < duration else {
                value = to
                velocity = duration > 0 ? distance * easing.slope(at: 1) / duration : 0
                return elapsed - duration
            }
            let progress = elapsed / duration
            value = stepStart + distance * easing.value(at: progress)
            velocity = distance * easing.slope(at: progress) / duration
            return nil

        case .spring(let to, let stiffness, let damping, let mass, let velocity, let overshoot):
            let v0 = velocity ?? stepVelocity
            let offset = stepStart - to
            let state = Spring.state(
                offset: offset, velocity: v0,
                stiffness: stiffness, damping: damping, mass: mass, at: elapsed
            )
            guard state.settled || (!overshoot && state.offset * offset <= 0) else {
                value = to + state.offset
                self.velocity = state.velocity
                return nil
            }
            value = to
            self.velocity = 0
            return 0

        case .decay(let velocity, let rate, let min, let max, let rubberBand):
            let v0 = velocity ?? stepVelocity
            let left = exp(-rate * elapsed)
            let position = stepStart + v0 / rate * (1 - left)
            let bounded = SharedValueMotion.Decay.clamp(position, min: min, max: max)
            let nearest = SharedValueMotion.Decay.clamp(stepStart, min: min, max: max)
            if rubberBand, bounded != position || nearest != stepStart {
                let limit = nearest != stepStart ? nearest : bounded
                return playRubberBand(to: limit, from: nearest != stepStart ? nil : (limit - stepStart) * rate / v0, velocity: v0, rate: rate)
            }
            // Done at a limit, or a thousandth from where it is going.
            guard v0 == 0 || left <= 0.001 || bounded != position else {
                value = position
                self.velocity = v0 * left
                return nil
            }
            value = bounded != position ? bounded : SharedValueMotion.Decay.end(from: stepStart, velocity: v0, rate: rate, min: min, max: max)
            self.velocity = 0
            return 0
        }
    }

    /// A decay that is past a limit, or began there. It springs back with the
    /// speed it had at the limit: what was left after losing `lost` of it,
    /// nil for one that began past it.
    private mutating func playRubberBand(to limit: Double, from lost: Double?, velocity v0: Double, rate: Double) -> Double? {
        let left = 1 - (lost ?? 0)
        // Brings the value back without swinging past the limit.
        let state = Spring.state(
            offset: lost == nil ? stepStart - limit : 0, velocity: v0 * left,
            stiffness: 120, damping: 22, mass: 1, at: max(0, elapsed + log(left) / rate)
        )
        value = state.settled ? limit : limit + state.offset
        velocity = state.settled ? 0 : state.velocity
        return state.settled ? 0 : nil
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

// Inside the types that use them: a plugin's code is built into the same
// module, where a `Spring` of its own would clash with one out here.

private extension SharedValueRun {
    /// A damped spring, solved rather than stepped, so it is the same at any
    /// frame rate.
    enum Spring {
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
}

private extension SharedValueMotion {
    enum Decay {
        static func end(from start: Double, velocity: Double, rate: Double, min: Double?, max: Double?) -> Double {
            clamp(start + velocity / rate, min: min, max: max)
        }

        static func clamp(_ value: Double, min low: Double?, max high: Double?) -> Double {
            max(low ?? -.infinity, min(high ?? .infinity, value))
        }
    }
}

/// How a timing gets from start to end.
enum SharedValueEasing: Hashable {
    /// The control points of a cubic-bezier.
    case bezier([Double])
    /// The curve's values at even distances, first to last. With `hold` it
    /// jumps from one to the next instead of moving between them.
    case table([Double], hold: Bool)

    static let maxEntries = 512

    init?(_ raw: [String: Any]) {
        let key = raw["table"] == nil ? "curve" : "table"
        guard let points = raw[key] as? [Any], points.count <= Self.maxEntries else { return nil }
        let numbers = points.compactMap(SharedValueMotion.number)
        guard numbers.count == points.count else { return nil }

        if key == "table" {
            let hold = raw["hold"] as? Bool ?? false
            guard numbers.count >= (hold ? 1 : 2) else { return nil }
            self = .table(numbers, hold: hold)
        } else {
            guard numbers.count == 4, (0...1).contains(numbers[0]), (0...1).contains(numbers[2]) else { return nil }
            self = .bezier(numbers)
        }
    }

    /// `x` runs from 0 to 1.
    func value(at x: Double) -> Double {
        switch self {
        case .bezier(let curve):
            return CubicBezier.value(curve, at: x)
        case .table(let table, hold: true):
            return x >= 1 ? 1 : table[max(0, Int(x * Double(table.count)))]
        case .table(let table, hold: false):
            let place = min(max(x, 0), 1) * Double(table.count - 1)
            let index = min(Int(place), table.count - 2)
            return table[index] + (place - Double(index)) * (table[index + 1] - table[index])
        }
    }

    /// How fast `value` changes at `x`, as a fraction of the whole way per
    /// whole duration. One that jumps has no speed to carry on with.
    func slope(at x: Double) -> Double {
        if case .table(_, hold: true) = self { return 0 }
        let step = 0.001
        let low = max(0, x - step)
        let high = min(1, low + step)
        return (value(at: high) - value(at: low)) / (high - low)
    }
}

/// How fast something other than a motion, such as a finger, is moving a
/// value, from its writes.
struct SharedValueSpeed {
    /// Seconds without a write after which the value counts as still. Long
    /// enough for PHP to answer a finger that lifted.
    private static let memory = 0.12

    private var value: Double
    private var time: Double
    private var speed: Double = 0

    init(_ value: Double, at time: Double) {
        self.value = value
        self.time = time
    }

    mutating func moved(to value: Double, at time: Double) {
        let passed = time - self.time
        // A second write in the same instant, as when a finger lifts, says
        // nothing about the speed.
        guard passed >= 0.002 else {
            self.value = value
            return
        }
        let latest = passed > Self.memory ? 0 : (value - self.value) / passed
        speed = passed > Self.memory ? 0 : speed == 0 ? latest : speed * 0.4 + latest * 0.6
        self.value = value
        self.time = time
    }

    /// Units per second.
    func current(at time: Double) -> Double {
        time - self.time > Self.memory ? 0 : speed
    }
}

private extension SharedValueEasing {
    /// CSS `cubic-bezier()`: `curve` is x1, y1, x2, y2.
    enum CubicBezier {
        static func value(_ curve: [Double], at x: Double) -> Double {
            if x <= 0 { return 0 }
            if x >= 1 { return 1 }
            return point(curve[1], curve[3], solve(curve, x))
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
}
