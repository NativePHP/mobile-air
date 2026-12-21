import Testing
@testable import NativePHP

/// The references PHP's `SharedValueFormulaTest.php` asserts it sends, with
/// the numbers it works out for them. Kotlin twin: `SharedValueFormulaTest.kt`.
struct SharedValueFormulaTests {
    private func value(_ ref: String, _ values: [Int: Double] = [:]) -> Double? {
        SharedValueFormula(ref)?.value { values[$0] }
    }

    private func color(_ ref: String, _ values: [Int: Double] = [:]) -> UInt32? {
        SharedValueFormula(ref)?.color { values[$0] }
    }

    @Test func runsAChainOfSteps() {
        #expect(value("__sv:1", [1: 7]) == 7)
        #expect(value("__sv:1|interp:0,100,200:0,1,0|clamp:0.25,1", [1: 150]) == 0.5)
        #expect(value("__sv:1|interp:0,100,200:0,1,0|clamp:0.25,1", [1: 500]) == 0.25)
        #expect(value("__sv:1|mul:2|sub:3|div:4", [1: 5]) == 1.75)
        #expect(value("__sv:1|min:10|max:4", [1: 50]) == 10)
    }

    @Test func combinesValues() {
        #expect(value("__sv:1:10|__sv:2:5|mul:2|add", [1: 1, 2: 3]) == 7)
        #expect(value("__sv:1:10|__sv:2:5|sub|__sv:3:4|mul", [1: 1, 2: 3, 3: 10]) == -20)
        #expect(value("__sv:1:10|__sv:1:10|min", [1: 6]) == 6)
        #expect(value("__sv:1:10|__sv:2:0|div") == 0)
    }

    @Test func fallsBackToTheNumberInTheReference() {
        #expect(value("__sv:1:10|__sv:2:5|add", [2: 1]) == 11)
        #expect(value("__sv:1|add:5") == nil)
    }

    @Test func mixesColours() {
        let ref = "__sv:1|color:0,100,200:00000000,FFFF0000,FF0000FF"
        #expect(color(ref, [1: -5]) == 0x0000_0000)
        #expect(color(ref, [1: 50]) == 0x80FF_0000)
        #expect(color(ref, [1: 150]) == 0xFF80_0080)
        #expect(color(ref, [1: 900]) == 0xFF00_00FF)
        #expect(color("__sv:1", [1: 1]) == nil)
    }

    @Test func survivesWhatPhpWouldNotSend() {
        #expect(SharedValueFormula("12") == nil)
        #expect(SharedValueFormula("__sv:x") == nil)
        #expect(value("__sv:1|add", [1: 1]) == nil)
        #expect(value("__sv:1|teleport:3|interp:1:2|add:nan", [1: 1]) == 1)
        #expect(value("__sv:1|mul:1e300|mul:1e300", [1: 1]) == nil)
    }
}
