import Testing
@testable import NativePHP

/// Kotlin twin: `SharedValueTiltTest.kt`.
struct SharedValueTiltTests {
    @Test func readsHowTheDeviceIsHeld() {
        let flat = SharedValueTilt(upX: 0, upY: 0, quarterTurns: 0)
        #expect(flat.x == 0 && flat.y == 0)

        let upright = SharedValueTilt(upX: 0, upY: 1, quarterTurns: 0)
        #expect(upright.x == 0 && upright.y == 90)

        // Its left side is up, so it leans to the right.
        #expect(SharedValueTilt(upX: -0.5, upY: 0, quarterTurns: 0).x == 30)
    }

    /// Upright in the reader's hands whichever way it is turned.
    @Test(arguments: [(0, 0.0, 1.0), (1, 1.0, 0.0), (2, 0.0, -1.0), (3, -1.0, 0.0)])
    func followsTheScreen(quarterTurns: Int, upX: Double, upY: Double) {
        let tilt = SharedValueTilt(upX: upX, upY: upY, quarterTurns: quarterTurns)
        #expect(tilt.x == 0 && tilt.y == 90)
    }

    @Test func staysInRangeOnANoisyReading() {
        #expect(SharedValueTilt(upX: -1.02, upY: 0, quarterTurns: 0).x == 90)
    }
}
