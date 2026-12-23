import SwiftUI
import Testing

@testable import NativePHP

struct SharedValuePathTests {
    @Test func drawsTheFourCommands() {
        var expected = Path()
        expected.move(to: CGPoint(x: 10, y: 10))
        expected.addLine(to: CGPoint(x: 20, y: -10.5))
        expected.addCurve(to: CGPoint(x: 10, y: 20), control1: CGPoint(x: 20, y: 15), control2: CGPoint(x: 15, y: 20))
        expected.closeSubpath()

        #expect(SharedValuePath("M10 10L20 -10.5C20 15 15 20 10 20Z").path() == expected)
        #expect(SharedValuePath("M1 1L3 3").path(CGAffineTransform(scaleX: 2, y: 3)).currentPoint == CGPoint(x: 6, y: 9))
    }

    @Test func stopsWhereTheNumbersDo() {
        #expect(SharedValuePath("M10 10L20").path().currentPoint == CGPoint(x: 10, y: 10))
        #expect(SharedValuePath("").path().isEmpty)
    }

    @Test func turnsOnePathIntoAnother() throws {
        let stops = try #require(SharedValuePath.Stops(input: "0,1,3", paths: "M0 0L10 0|M0 10L20 10|M0 0L0 0"))

        #expect(stops.path(at: -1) == SharedValuePath("M0 0L10 0"))
        #expect(stops.path(at: 0.5) == SharedValuePath("M0 5L15 5"))
        #expect(stops.path(at: 2) == SharedValuePath("M0 5L10 5"))
        #expect(stops.path(at: 9) == SharedValuePath("M0 0L0 0"))
    }

    @Test func needsAPathForEveryStop() {
        #expect(SharedValuePath.Stops(input: "0,1", paths: "M0 0L1 1") == nil)
        #expect(SharedValuePath.Stops(input: "", paths: "") == nil)
    }
}
