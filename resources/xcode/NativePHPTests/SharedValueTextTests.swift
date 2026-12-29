import Testing

@testable import NativePHP

/// The same numbers as `SharedValueFormsTest.php` and `SharedValueTextTest.kt`.
struct SharedValueTextTests {
    @Test(arguments: [
        (41.6, SharedValueText(), "42"),
        (2.5, SharedValueText(), "3"),
        (-2.5, SharedValueText(), "-3"),
        (-0.2, SharedValueText(), "0"),
        (1_234_567.891, SharedValueText(decimals: 2, prefix: "$", separator: ","), "$1,234,567.89"),
        (-1234.5, SharedValueText(decimals: 1, prefix: "$", separator: ","), "-$1,234.5"),
        (999, SharedValueText(separator: ","), "999"),
        (1000, SharedValueText(decimals: 2, suffix: " €", separator: ".", point: ","), "1.000,00 €"),
        (0.05, SharedValueText(decimals: 1), "0.1"),
        (3, SharedValueText(decimals: 3), "3.000"),
        (1e30, SharedValueText(), "9000000000000000"),
        (.nan, SharedValueText(), ""),
    ] as [(Double, SharedValueText, String)])
    func writesANumberOut(number: Double, text: SharedValueText, expected: String) {
        #expect(text.string(number) == expected)
    }

    @Test(arguments: [
        (0, 0, "0:00"), (59.99, 0, "0:59"), (245, 0, "4:05"), (3845, 0, "1:04:05"), (65.255, 2, "1:05.25"), (-65, 0, "-1:05"),
    ] as [(Double, Int, String)])
    func writesSecondsAsAClock(seconds: Double, decimals: Int, expected: String) {
        #expect(SharedValueText(decimals: decimals, isTime: true).string(seconds) == expected)
    }
}
