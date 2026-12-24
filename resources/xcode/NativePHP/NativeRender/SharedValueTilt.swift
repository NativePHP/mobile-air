import Foundation

/// How a device is held, from the direction it feels as up.
///
/// Android twin: `ui/nativerender/SharedValueTilt.kt`.
struct SharedValueTilt: Equatable {
    /// Degrees the device leans to its right.
    let x: Double
    /// Degrees it stands up from lying flat.
    let y: Double

    /// `upX` and `upY` are the parts of the upward direction (of length 1)
    /// that run along the device's right and top. `quarterTurns` is how far
    /// the device is turned counterclockwise from upright, with the screen
    /// turned back to face the reader.
    init(upX: Double, upY: Double, quarterTurns: Int) {
        let (right, top): (Double, Double)
        switch quarterTurns {
        case 1: (right, top) = (-upY, upX)
        case 2: (right, top) = (-upX, -upY)
        case 3: (right, top) = (upY, -upX)
        default: (right, top) = (upX, upY)
        }

        x = Self.degrees(-right)
        y = Self.degrees(top)
    }

    /// To a tenth, so a device lying still draws nothing.
    private static func degrees(_ part: Double) -> Double {
        let degrees = asin(min(1, max(-1, part))) * 180 / .pi
        return (degrees * 10).rounded() / 10 + 0
    }
}
