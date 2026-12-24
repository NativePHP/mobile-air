import Foundation

/// A number written out as PHP's `SharedValue::text()` and `time()` say, for
/// a text that counts along with a shared value.
///
/// Android twin: `ui/nativerender/SharedValueText.kt`. PHP writes the same in
/// `SharedText::value()`.
struct SharedValueText {
    private static let maxDecimals = 6
    /// Whole numbers are exact in a Double up to here.
    private static let largest = 9.0e15

    var decimals = 0
    var prefix = ""
    var suffix = ""
    var separator = ""
    var point = "."
    var isTime = false

    init(decimals: Int = 0, prefix: String = "", suffix: String = "", separator: String = "", point: String = ".", isTime: Bool = false) {
        self.decimals = min(max(decimals, 0), Self.maxDecimals)
        self.prefix = prefix
        self.suffix = suffix
        self.separator = separator
        self.point = point
        self.isTime = isTime
    }

    init(props: GenericProps) {
        self.init(
            decimals: props.getInt("text_decimals"),
            prefix: props.getString("text_prefix", default: ""),
            suffix: props.getString("text_suffix", default: ""),
            separator: props.getString("text_separator", default: ""),
            point: props.getString("text_point", default: "."),
            isTime: props.getString("text_style", default: "") == "time"
        )
    }

    func string(_ number: Double) -> String {
        guard number.isFinite else { return "" }

        var scale = 1
        for _ in 0..<decimals { scale *= 10 }

        let size = min(Self.largest, abs(number) * Double(scale))
        // A clock says 0:59 until the minute is up.
        let units = Int((isTime ? size + 1e-6 : size + 0.5).rounded(.down))
        let whole = units / scale
        let fraction = decimals == 0 ? "" : point + Self.padded(units % scale, to: decimals)

        return (number < 0 && units > 0 ? "-" : "") + prefix + (isTime ? Self.clock(whole) : grouped(whole)) + fraction + suffix
    }

    private static func clock(_ seconds: Int) -> String {
        let minutes = seconds / 60
        return minutes < 60
            ? "\(minutes):" + padded(seconds % 60, to: 2)
            : "\(minutes / 60):" + padded(minutes % 60, to: 2) + ":" + padded(seconds % 60, to: 2)
    }

    private static func padded(_ number: Int, to length: Int) -> String {
        let digits = String(number)
        return String(repeating: "0", count: max(0, length - digits.count)) + digits
    }

    private func grouped(_ number: Int) -> String {
        let digits = String(number)
        guard !separator.isEmpty, digits.count > 3 else { return digits }

        var written = ""
        for (index, digit) in digits.enumerated() {
            if index > 0, (digits.count - index) % 3 == 0 { written += separator }
            written.append(digit)
        }
        return written
    }
}

extension SharedValueStore {
    /// The text bound with `:text`, or nil when nothing is. PHP's own text is
    /// for a value without a number.
    func boundText(in props: GenericProps) -> String? {
        let ref = props.getString("text_sv", default: "")
        guard !ref.isEmpty else { return nil }
        return number(ref).map { SharedValueText(props: props).string($0) } ?? props.getString("text")
    }
}
