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

    @Test func goesOnPastTheStopsWhenToldTo() {
        func at(_ side: String, _ v: Double) -> Double? { value("__sv:1|interp:0,100,200:0,1,3\(side)", [1: v]) }
        #expect([-100, 150, 300].map { at(":both", $0) } == [-1, 2, 5])
        #expect([-100, 300].map { at(":above", $0) } == [0, 5])
        #expect([-100, 300].map { at(":below", $0) } == [-1, 3])
        #expect([-100, 300].map { at("", $0) } == [0, 3])
        #expect(value("__sv:1|interp:0,1:0,1:sideways", [1: 1]) == nil)
        #expect(value("__sv:1|interp:1,1:4,5:both", [1: 0]) == 4)
    }

    @Test func aNumberThatIsNotOneStaysSo() {
        #expect(value("__sv:1|sqrt|clamp:0,1|finite", [1: -4]) == 0)
        #expect(value("__sv:1|sqrt|max:5|finite", [1: -4]) == 0)
    }

    /// Those of `SharedValueFunctionTest.php`, at -7.5 and 2.
    @Test(arguments: [
        ("__sv:1|let:0|gt:0|get:0|get:0|div:4|if|finite", -1.875),
        ("__sv:1:-7.5|lt:0|__sv:2:2|let:0|gte:3|not|and|get:0|eq:9|or|finite", 1),
        ("__sv:1:-7.5|let:0|__sv:2:2|let:1|lte|get:0|get:1|ne|mul:2|add|finite", 3),
        ("__sv:1|let:0|round|mul:1000|get:0|floor|mul:100|add|get:0|ceil|mul:10|add|get:0|trunc|add|finite", -8877),
        ("__sv:1:-7.5|__sv:2:2|let:0|mod|get:0|pow:3|add|get:0|under:2|pow|add|finite", 10.5),
        ("__sv:1:-7.5|let:0|sin|get:0|cos|add|__sv:2:2|let:1|tan|add|get:0|get:1|atan2|add|get:1|atan|add|finite", -2.9794497394546973),
        ("__sv:2|let:0|sqrt|get:0|exp|add|get:0|log|add|get:0|mul:-1|abs|add|get:0|div:4|let:1|asin|add|get:1|acos|add|finite", 13.067213168658627),
        ("__sv:1|sqrt|finite", 0),
        ("__sv:1|sqrt|trunc|gt:-1|finite", 1),
        ("__sv:2|let:0|sub:2|under:5|div|get:0|trunc|mod:0|add|finite", 0),
    ] as [(String, Double)]) func runsFunctions(ref: String, result: Double) throws {
        let value = try #require(value(ref, [1: -7.5, 2: 2]))
        #expect(abs(value - result) < 1e-12)
    }

    @Test func doesNotTurnAnAngleAroundAtRest() {
        #expect(value("__sv:1|let:0|get:0|atan2", [1: -0.0]) == 0)
    }

    @Test func stopsAtAStepFromNewerPhpCode() {
        #expect(value("__sv:1|teleport:3", [1: 1]) == nil)
        #expect(SharedValueFormula("__sv:1|let:5000") == nil)
        #expect(SharedValueFormula("__sv:1|get:-1") == nil)
    }

    @Test func survivesWhatPhpWouldNotSend() {
        #expect(SharedValueFormula("12") == nil)
        #expect(SharedValueFormula("__sv:x") == nil)
        #expect(value("__sv:1|add", [1: 1]) == nil)
        #expect(value("__sv:1|if", [1: 1]) == nil)
        #expect(value("__sv:1|get:3", [1: 1]) == 0)
        #expect(value("__sv:1|interp:1:2|add:nan", [1: 1]) == 1)
        #expect(value("__sv:1|mul:1e300|mul:1e300", [1: 1]) == nil)
    }

    @Test func followsItsNumbersThoughItKeepsTheLastResult() throws {
        let formula = try #require(SharedValueFormula("__sv:1|__sv:2:5|mul:2|add"))
        #expect(formula.value { _ in nil } == nil)
        #expect(formula.value { [1: 1][$0] } == 11)
        #expect(formula.value { [1: 1][$0] } == 11)
        #expect(formula.value { [1: 1, 2: 0][$0] } == 1)
        #expect(formula.value { [1: 4, 2: 0][$0] } == 4)
        #expect(formula.value { [1: 1][$0] } == 11)
        #expect(formula.value { _ in nil } == nil)
    }

    @Test func parsesEachReferenceOnceHoweverManyMoveTogether() {
        var cache = SharedValueFormulaCache(limit: 100)
        for _ in 0..<60 {
            for id in 1...100 { _ = cache.formula("__sv:\(id)|mul:2") }
        }
        #expect(cache.parsed == 100)
    }

    @Test func letsGoOfReferencesNobodyAsksForAnymore() {
        var cache = SharedValueFormulaCache(limit: 10)
        _ = cache.formula("__sv:1")
        for id in 2...40 { _ = cache.formula("__sv:\(id)") }
        _ = cache.formula("__sv:1")
        #expect(cache.parsed == 41)
        #expect(cache.formula("12") == nil)
    }
}
