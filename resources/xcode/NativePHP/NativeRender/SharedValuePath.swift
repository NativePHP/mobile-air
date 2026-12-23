import SwiftUI

/// The line of a `<native:path>`, and one that turns into others along with a
/// shared value.
///
/// PHP has brought it down to four commands with the numbers for them behind
/// each, all from the top left: `M10 10L20 10C20 15 15 20 10 20Z`. The paths
/// that turn into each other have the same commands, so only numbers move.
///
/// Android twin: `ui/nativerender/SharedValuePath.kt`.
struct SharedValuePath: Equatable {
    private let commands: [UInt8]
    private let numbers: [CGFloat]

    init(_ data: String) {
        var commands: [UInt8] = []
        var numbers: [CGFloat] = []
        var digits = ""

        func finish() {
            if !digits.isEmpty { numbers.append(CGFloat(Double(digits) ?? 0)) }
            digits = ""
        }

        for byte in data.utf8 {
            switch byte {
            case UInt8(ascii: "M"), UInt8(ascii: "L"), UInt8(ascii: "C"), UInt8(ascii: "Z"):
                finish()
                commands.append(byte)
            case UInt8(ascii: " "):
                finish()
            default:
                digits.unicodeScalars.append(Unicode.Scalar(byte))
            }
        }
        finish()

        self.init(commands: commands, numbers: numbers)
    }

    private init(commands: [UInt8], numbers: [CGFloat]) {
        self.commands = commands
        self.numbers = numbers
    }

    /// Draws it into a box's place on the screen.
    func path(_ transform: CGAffineTransform = .identity) -> Path {
        var path = Path()
        var at = 0

        func point() -> CGPoint? {
            guard at + 1 < numbers.count else { return nil }
            defer { at += 2 }
            return CGPoint(x: numbers[at], y: numbers[at + 1]).applying(transform)
        }

        for command in commands {
            switch command {
            case UInt8(ascii: "M"):
                guard let to = point() else { return path }
                path.move(to: to)
            case UInt8(ascii: "L"):
                guard let to = point() else { return path }
                path.addLine(to: to)
            case UInt8(ascii: "C"):
                guard let first = point(), let second = point(), let to = point() else { return path }
                path.addCurve(to: to, control1: first, control2: second)
            default:
                path.closeSubpath()
            }
        }
        return path
    }

    /// `to` some part of the way.
    func mixed(with to: SharedValuePath, _ t: CGFloat) -> SharedValuePath {
        guard to.numbers.count == numbers.count else { return t < 0.5 ? self : to }
        return SharedValuePath(commands: commands, numbers: zip(numbers, to.numbers).map { $0 + t * ($1 - $0) })
    }

    /// Paths by the number a shared value has for each.
    struct Stops {
        let input: [Double]
        let paths: [SharedValuePath]

        /// nil unless there is a path for every stop.
        init?(input: String, paths: String) {
            let input = input.split(separator: ",").compactMap { Double($0) }
            let paths = paths.split(separator: "|").map { SharedValuePath(String($0)) }
            guard !input.isEmpty, input.count == paths.count else { return nil }
            self.input = input
            self.paths = paths
        }

        func path(at value: Double) -> SharedValuePath {
            if value <= input[0] { return paths[0] }
            for i in input.indices.dropFirst() where value <= input[i] {
                let t = (value - input[i - 1]) / (input[i] - input[i - 1])
                return paths[i - 1].mixed(with: paths[i], CGFloat(t))
            }
            return paths[paths.count - 1]
        }
    }
}
