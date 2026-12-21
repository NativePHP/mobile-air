import Foundation

/// A `__sv:` reference from PHP, ready to be worked out every frame.
///
///   `__sv:42`                               the value itself
///   `__sv:42|interp:0,200:1,0|clamp:0,1`    a chain of steps on it
///   `__sv:1:0|__sv:2:5|mul:2|add`           value 1 + value 2 * 2
///   `__sv:42|color:0,200:FF000000,00FFFFFF` a colour
///
/// Each value goes on a stack. A step works on the top one, and one without
/// an argument takes the top two. In a formula over several values each id
/// carries the number it has until native has one for it.
///
/// Android twin: `ui/nativerender/SharedValueFormula.kt`. PHP does the same
/// sums in `SharedValue::value()` and `SharedColor::value()`.
struct SharedValueFormula {
    private enum Token {
        case value(id: Int, initial: Double?)
        case interpolate(input: [Double], output: [Double])
        case clamp(min: Double, max: Double)
        /// nil takes the second number off the stack.
        case math(Operation, by: Double?)
    }

    private enum Operation: String {
        case add, sub, mul, div, min, max

        func callAsFunction(_ a: Double, _ b: Double) -> Double {
            switch self {
            case .add: return a + b
            case .sub: return a - b
            case .mul: return a * b
            case .div: return b == 0 ? 0 : a / b
            case .min: return Swift.min(a, b)
            case .max: return Swift.max(a, b)
            }
        }
    }

    /// Every value it reads.
    let ids: [Int]
    private let tokens: [Token]
    /// The last step of a colour, which has no number to go on with.
    private let colors: (input: [Double], argb: [UInt32])?

    /// nil for a string that isn't a reference. A step it can't read is
    /// left out, as a shell older than the PHP code would need.
    init?(_ ref: String) {
        guard ref.hasPrefix("__sv:") else { return nil }

        var tokens: [Token] = []
        var ids: [Int] = []
        var colors: (input: [Double], argb: [UInt32])?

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
                guard args.count == 2 else { continue }
                let input = args[0].compactMap(Self.number)
                let output = args[1].compactMap(Self.number)
                guard input.count >= 2, input.count == output.count else { continue }
                tokens.append(.interpolate(input: input, output: output))
            case "clamp":
                guard let bounds = args.first?.compactMap(Self.number), bounds.count == 2 else { continue }
                tokens.append(.clamp(min: bounds[0], max: bounds[1]))
            case "color":
                guard args.count == 2 else { continue }
                let input = args[0].compactMap(Self.number)
                let argb = args[1].compactMap { UInt32($0, radix: 16) }
                guard input.count >= 2, input.count == argb.count else { continue }
                colors = (input, argb)
            default:
                guard let operation = Operation(rawValue: op) else { continue }
                let by = args.first?.first.flatMap(Self.number)
                guard args.isEmpty || by != nil else { continue }
                tokens.append(.math(operation, by: by))
            }
        }

        guard !ids.isEmpty else { return nil }
        self.ids = ids
        self.tokens = tokens
        self.colors = colors
    }

    /// nil while a value has no number at all: neither `read` nor the
    /// reference knows one.
    func value(_ read: (Int) -> Double?) -> Double? {
        // Read them all first, so a view observes every one of them even
        // when the first has no number yet.
        let current = ids.map(read)
        var next = 0
        var stack: [Double] = []

        for token in tokens {
            if case .value(_, let initial) = token {
                guard let number = current[next] ?? initial else { return nil }
                next += 1
                stack.append(number)
                continue
            }

            guard var top = stack.popLast() else { return nil }

            switch token {
            case .value:
                break
            case .interpolate(let input, let output):
                let (from, to, t) = Self.place(top, in: input)
                top = output[from] + t * (output[to] - output[from])
            case .clamp(let low, let high):
                top = max(low, min(high, top))
            case .math(let operation, let by):
                if let by {
                    top = operation(top, by)
                } else {
                    guard let first = stack.popLast() else { return nil }
                    top = operation(first, top)
                }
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
    /// which PHP sends in rising order.
    private static func place(_ v: Double, in input: [Double]) -> (Int, Int, Double) {
        if v <= input[0] { return (0, 0, 0) }
        for i in 1..<input.count where v <= input[i] {
            return (i - 1, i, (v - input[i - 1]) / (input[i] - input[i - 1]))
        }

        return (input.count - 1, input.count - 1, 0)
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
