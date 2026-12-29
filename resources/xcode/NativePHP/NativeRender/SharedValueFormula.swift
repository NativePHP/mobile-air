import Foundation

/// A `__sv:` reference from PHP, ready to be worked out every frame.
///
///   `__sv:42`                               the value itself
///   `__sv:42|interp:0,200:1,0|clamp:0,1`    a chain of steps on it
///   `__sv:1:0|__sv:2:5|mul:2|add`           value 1 + value 2 * 2
///   `__sv:42|color:0,200:FF000000,00FFFFFF` a colour
///
/// Each value goes on a stack. A step works on the top one, and one that needs
/// two numbers and carries none takes the top two. In a formula over several
/// values each id carries the number it has until native has one for it.
///
/// A PHP function given to `map()` or `derive()` arrives as the same kind of
/// list. It has nothing to jump to or repeat, so it takes as long as it is.
/// True is 1 and false is 0; anything but 0 counts as true.
///
/// Android twin: `ui/nativerender/SharedValueFormula.kt`. PHP does the same
/// sums in `Functions/Program.php` and `SharedColor::value()`.
struct SharedValueFormula {
    private enum Token {
        case value(id: Int, initial: Double?)
        case number(Double)
        /// Goes on past the first or the last stop along the same line when
        /// told to.
        case interpolate(input: [Double], output: [Double], below: Bool, above: Bool)
        case clamp(min: Double, max: Double)
        case one(One)
        /// nil takes the second number off the stack.
        case two(Two, by: Double?)
        /// Puts a number under the top one.
        case under(Double)
        /// Takes a condition, and the numbers for true and for false.
        case choose
        /// Keeps the top number for later, and gets it back.
        case keep(slot: Int)
        case kept(slot: Int)
    }

    /// Steps on one number.
    private enum One: String {
        case not, abs, sqrt, exp, log, sin, cos, tan, asin, acos, atan, floor, ceil, round, trunc, finite

        func callAsFunction(_ a: Double) -> Double {
            switch self {
            case .not: return a == 0 ? 1 : 0
            case .abs: return Swift.abs(a)
            case .sqrt: return a.squareRoot()
            case .exp: return Foundation.exp(a)
            case .log: return Foundation.log(a)
            case .sin: return Foundation.sin(a)
            case .cos: return Foundation.cos(a)
            case .tan: return Foundation.tan(a)
            case .asin: return Foundation.asin(a)
            case .acos: return Foundation.acos(a)
            case .atan: return Foundation.atan(a)
            case .floor: return a.rounded(.down)
            case .ceil: return a.rounded(.up)
            case .round: return a.rounded(.toNearestOrAwayFromZero)
            case .trunc: return a.isFinite ? a.rounded(.towardZero) : 0
            case .finite: return a.isFinite ? a : 0
            }
        }
    }

    /// Steps on two.
    private enum Two: String {
        case add, sub, mul, div, mod, pow, atan2, min, max, lt, lte, gt, gte, eq, ne, and, or

        func callAsFunction(_ a: Double, _ b: Double) -> Double {
            switch self {
            case .add: return a + b
            case .sub: return a - b
            case .mul: return a * b
            case .div: return b == 0 ? 0 : a / b
            case .mod: return b == 0 ? 0 : a.truncatingRemainder(dividingBy: b)
            case .pow: return Foundation.pow(a, b)
            // Adding 0 takes the minus off -0, which would turn an angle at
            // rest around.
            case .atan2: return Foundation.atan2(a + 0, b + 0)
            // Swift's own leave out one that isn't a number.
            case .min: return a.isNaN || b.isNaN ? .nan : Swift.min(a, b)
            case .max: return a.isNaN || b.isNaN ? .nan : Swift.max(a, b)
            case .lt: return a < b ? 1 : 0
            case .lte: return a <= b ? 1 : 0
            case .gt: return a > b ? 1 : 0
            case .gte: return a >= b ? 1 : 0
            case .eq: return a == b ? 1 : 0
            case .ne: return a != b ? 1 : 0
            case .and: return a != 0 && b != 0 ? 1 : 0
            case .or: return a != 0 || b != 0 ? 1 : 0
            }
        }
    }

    /// Every value it reads.
    let ids: [Int]
    private let tokens: [Token]
    /// The last step of a colour, which has no number to go on with.
    private let colors: (input: [Double], argb: [UInt32])?
    private let slots: Int
    /// False with a step it doesn't know, from PHP code newer than the shell.
    /// It then has no result, which leaves a prop at PHP's number for it.
    private let isKnown: Bool
    private let latest = Latest()

    /// What it came to last, and with which numbers. Many nodes can be bound
    /// to one formula, and only the first to ask in a frame works it out.
    private final class Latest {
        var numbers: [Double?]?
        var result: Double?
    }

    /// nil for a string that isn't a reference.
    init?(_ ref: String) {
        guard ref.hasPrefix("__sv:") else { return nil }

        var tokens: [Token] = []
        var ids: [Int] = []
        var colors: (input: [Double], argb: [UInt32])?
        var slots = 0
        var isKnown = true

        for part in ref.split(separator: "|") {
            let fields = part.split(separator: ":").map(String.init)
            guard let op = fields.first else { continue }
            let args = fields.dropFirst().map { $0.split(separator: ",").map(String.init) }

            switch op {
            case "__sv":
                guard let id = args.first?.first.flatMap({ Int($0) }) else { return nil }
                ids.append(id)
                tokens.append(.value(id: id, initial: args.count > 1 ? args[1].first.flatMap(Self.number) : nil))
            case "interp":
                guard (2...3).contains(args.count) else { continue }
                let input = args[0].compactMap(Self.number)
                let output = args[1].compactMap(Self.number)
                guard input.count >= 2, input.count == output.count else { continue }
                let extend = args.count > 2 ? args[2].first : nil
                if ![nil, "below", "above", "both"].contains(extend) { isKnown = false }
                tokens.append(.interpolate(
                    input: input, output: output,
                    below: extend == "below" || extend == "both", above: extend == "above" || extend == "both"
                ))
            case "clamp":
                guard let bounds = args.first?.compactMap(Self.number), bounds.count == 2 else { continue }
                tokens.append(.clamp(min: bounds[0], max: bounds[1]))
            case "color":
                guard args.count == 2 else { continue }
                let input = args[0].compactMap(Self.number)
                let argb = args[1].compactMap { UInt32($0, radix: 16) }
                guard input.count >= 2, input.count == argb.count else { continue }
                colors = (input, argb)
            case "if":
                tokens.append(.choose)
            case "let", "get":
                guard let slot = args.first?.first.flatMap({ Int($0) }), (0..<Self.maxSlots).contains(slot) else { return nil }
                slots = max(slots, slot + 1)
                tokens.append(op == "let" ? .keep(slot: slot) : .kept(slot: slot))
            default:
                let number = args.first?.first.flatMap(Self.number)
                guard args.isEmpty || number != nil else { continue }
                if op == "number", let number {
                    tokens.append(.number(number))
                } else if op == "under", let number {
                    tokens.append(.under(number))
                } else if let two = Two(rawValue: op) {
                    tokens.append(.two(two, by: number))
                } else if let one = One(rawValue: op) {
                    tokens.append(.one(one))
                } else {
                    isKnown = false
                }
            }
        }

        guard !ids.isEmpty else { return nil }
        self.ids = ids
        self.tokens = tokens
        self.colors = colors
        self.slots = slots
        self.isKnown = isKnown
    }

    /// PHP refuses functions with more steps than this.
    private static let maxSlots = 1000

    /// nil while a value has no number at all: neither `read` nor the
    /// reference knows one.
    func value(_ read: (Int) -> Double?) -> Double? {
        // Read them all first, so a view observes every one of them even
        // when the first has no number yet.
        let current = ids.map(read)
        guard isKnown else { return nil }

        if latest.numbers != current {
            latest.result = result(of: current)
            latest.numbers = current
        }

        return latest.result
    }

    private func result(of current: [Double?]) -> Double? {
        var next = 0
        var stack: [Double] = []
        var kept = [Double](repeating: 0, count: slots)

        for token in tokens {
            switch token {
            case .value(_, let initial):
                guard let number = current[next] ?? initial else { return nil }
                next += 1
                stack.append(number)
                continue
            case .number(let number):
                stack.append(number)
                continue
            case .kept(let slot):
                stack.append(kept[slot])
                continue
            default:
                break
            }

            guard var top = stack.popLast() else { return nil }

            switch token {
            case .value, .number, .kept:
                break
            case .interpolate(let input, let output, let below, let above):
                let (from, to, t) = Self.place(top, in: input, below: below, above: above)
                top = output[from] + t * (output[to] - output[from])
            case .clamp(let low, let high):
                top = top.isNaN ? top : max(low, min(high, top))
            case .one(let step):
                top = step(top)
            case .two(let step, let by):
                if let by {
                    top = step(top, by)
                } else {
                    guard let first = stack.popLast() else { return nil }
                    top = step(first, top)
                }
            case .choose:
                guard let then = stack.popLast(), let condition = stack.popLast() else { return nil }
                if condition != 0 { top = then }
            case .under(let number):
                stack.append(number)
            case .keep(let slot):
                kept[slot] = top
            }

            stack.append(top)
        }

        return stack.last.flatMap { $0.isFinite ? $0 : nil }
    }

    /// ARGB, for a reference that ends in a colour.
    func color(_ read: (Int) -> Double?) -> UInt32? {
        guard let colors, let value = value(read) else { return nil }
        let (from, to, t) = Self.place(value, in: colors.input)

        return Self.mix(colors.argb[from], colors.argb[to], t)
    }

    /// The stops `v` lies between, and how far along. Any number of stops,
    /// which PHP sends in rising order. `below` the first and `above` the
    /// last it can go on, along the line of the two stops there.
    private static func place(_ v: Double, in input: [Double], below: Bool = false, above: Bool = false) -> (Int, Int, Double) {
        if v <= input[0] {
            return below && input[0] != input[1] ? (0, 1, (v - input[0]) / (input[1] - input[0])) : (0, 0, 0)
        }
        for i in 1..<input.count where v <= input[i] {
            return (i - 1, i, (v - input[i - 1]) / (input[i] - input[i - 1]))
        }

        let last = input.count - 1
        guard above, input[last] != input[last - 1] else { return (last, last, 0) }

        return (last - 1, last, (v - input[last - 1]) / (input[last] - input[last - 1]))
    }

    /// Weighted by opacity, so a fade from transparent has no black in it.
    private static func mix(_ from: UInt32, _ to: UInt32, _ t: Double) -> UInt32 {
        let fromAlpha = Double(from >> 24) * (1 - t)
        let toAlpha = Double(to >> 24) * t
        let alpha = fromAlpha + toAlpha
        guard alpha > 0 else { return 0 }

        var mixed = UInt32(alpha.rounded()) << 24
        for shift: UInt32 in [16, 8, 0] {
            let channel = Double(from >> shift & 0xFF) * fromAlpha + Double(to >> shift & 0xFF) * toAlpha
            mixed |= UInt32((channel / alpha).rounded()) << shift
        }

        return mixed
    }

    private static func number(_ string: String) -> Double? {
        Double(string).flatMap { $0.isFinite ? $0 : nil }
    }
}

/// Parsed references, as each is worked out on every frame.
///
/// Values made in `render()` bring new ids with every publish, so old ones have
/// to go. They do once `limit` others have been asked for since. A screen can
/// therefore have up to `limit` bound props without any of them being parsed
/// again while it moves.
struct SharedValueFormulaCache {
    private let limit: Int
    private var recent: [String: SharedValueFormula] = [:]
    private var earlier: [String: SharedValueFormula] = [:]
    /// How many references it had to parse.
    private(set) var parsed = 0

    init(limit: Int = 2048) {
        self.limit = limit
    }

    mutating func formula(_ ref: String) -> SharedValueFormula? {
        if let formula = recent[ref] { return formula }

        let known = earlier[ref]
        guard let formula = known ?? SharedValueFormula(ref) else { return nil }
        if known == nil { parsed += 1 }

        if recent.count >= limit {
            earlier = recent
            recent.removeAll()
        }
        recent[ref] = formula

        return formula
    }
}
