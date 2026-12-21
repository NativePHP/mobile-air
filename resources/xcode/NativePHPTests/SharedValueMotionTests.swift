import Testing
@testable import NativePHP

/// The same cases, with the same numbers, as SharedValueMotionTest.kt.
struct SharedValueMotionTests {
    private func timing(_ to: Double, _ ms: Double, _ curve: [Double] = [0, 0, 1, 1]) -> [String: Any] {
        ["kind": "timing", "to": to, "ms": ms, "curve": curve]
    }

    private func spring(_ to: Double, damping: Double = 20) -> [String: Any] {
        ["kind": "spring", "to": to, "stiffness": 200.0, "damping": damping, "mass": 1.0]
    }

    private func wait(_ ms: Double) -> [String: Any] {
        ["kind": "wait", "ms": ms]
    }

    private func parse(_ steps: [[String: Any]], times: Int = 1, reverse: Bool = false) -> SharedValueMotion? {
        SharedValueMotion(parameters: ["steps": steps, "times": times, "reverse": reverse, "wait": 0])
    }

    private func values(_ motion: SharedValueMotion?, every seconds: Double, count: Int) throws -> [Double] {
        var run = SharedValueRun(try #require(motion), from: 0)
        return (0..<count).map { _ in
            _ = run.advance(by: seconds)
            return (run.value * 100).rounded() / 100
        }
    }

    @Test func easesAlongACubicBezier() throws {
        let motion = parse([timing(100, 500, [0.42, 0, 0.58, 1])])
        #expect(try values(motion, every: 0.1, count: 5) == [8.17, 33.19, 66.81, 91.83, 100])
    }

    @Test func carriesLeftOverTimeIntoTheNextStep() throws {
        // 180 ms is 80 into the first timing, 360 ms is 60 into the second.
        let motion = parse([wait(100), timing(100, 200), timing(0, 100)])
        #expect(try values(motion, every: 0.18, count: 3) == [40, 40, 0])
    }

    @Test func playsEveryOtherRoundBackwards() throws {
        let motion = parse([timing(100, 100), timing(50, 100)], times: 2, reverse: true)
        #expect(try values(motion, every: 0.05, count: 8) == [50, 100, 75, 50, 75, 100, 50, 0])
    }

    @Test func springLandsOnTheSameValuesAtAnyFrameRate() throws {
        let motion = parse([timing(-10, 50), spring(100)])
        #expect(try values(motion, every: 0.2 / 6, count: 6).last == 69.33)
        #expect(try values(motion, every: 0.2 / 24, count: 24).last == 69.33)
    }

    @Test func springEndsExactlyOnItsTarget() throws {
        var run = SharedValueRun(try #require(parse([spring(100)])), from: 0)
        var frames = 0
        while !run.advance(by: 1.0 / 60), frames < 600 { frames += 1 }

        #expect(frames < 120)
        #expect(run.value == 100)
        #expect(run.velocity == 0)
    }

    @Test func springCarriesOnAtTheSpeedItIsGiven() throws {
        var run = SharedValueRun(try #require(parse([spring(0)])), from: 0, velocity: 500)
        _ = run.advance(by: 0.05)
        #expect(abs(run.value - 14.539) < 0.001)
    }

    @Test func manyShortRoundsInOneSlowFrameDoNotEndARepeat() throws {
        let steps = (0..<63).map { timing(Double($0), 0) } + [timing(1, 1)]
        var run = SharedValueRun(try #require(parse(steps, times: 0)), from: 0)
        let ended = run.advance(by: 0.25)
        #expect(!ended)
    }

    @Test func restsWhereItEndsOrStaysForOneThatNeverDoes() throws {
        #expect(parse([timing(1, 10), wait(5)])?.restingPoint(from: 3) == 1)
        #expect(parse([timing(1, 10)], times: 2, reverse: true)?.restingPoint(from: 3) == 3)
        #expect(parse([timing(1, 10)], times: 0)?.restingPoint(from: 3) == 3)
    }

    @Test func refusesWhatPhpWouldNotSend() {
        #expect(SharedValueMotion(parameters: [:]) == nil)
        #expect(parse([]) == nil)
        #expect(parse([["kind": "teleport"]]) == nil)
        #expect(parse([timing(1, 0)], times: 0) == nil)
        #expect(parse([timing(1, -5)]) == nil)
        #expect(parse([timing(1, 5, [0, 0, 1])]) == nil)
        #expect(parse([spring(1, damping: 0)]) == nil)
        #expect(parse(Array(repeating: timing(1, 5), count: 65)) == nil)
    }
}
