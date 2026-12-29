import SwiftUI
import Testing

@testable import NativePHP

/// One effect stands in for SwiftUI's own chain of them, so it has to put
/// every point where that chain does.
struct NodeTurnEffectTests {
    private let size = CGSize(width: 120, height: 80)

    private func corners(_ transform: ProjectionTransform) -> [CGPoint] {
        [CGPoint(x: 0, y: 0), CGPoint(x: 120, y: 0), CGPoint(x: 0, y: 80), CGPoint(x: 120, y: 80), CGPoint(x: 60, y: 40)]
            .map { $0.applying(transform) }
    }

    private func isSame(_ a: ProjectionTransform, _ b: ProjectionTransform) -> Bool {
        zip(corners(a), corners(b)).allSatisfy { abs($0.x - $1.x) < 1e-6 && abs($0.y - $1.y) < 1e-6 }
    }

    private func chain(scaleX: CGFloat, scaleY: CGFloat, rotate: Double) -> ProjectionTransform {
        _ScaleEffect(scale: CGSize(width: scaleX, height: scaleY)).effectValue(size: size)
            .concatenating(_RotationEffect(angle: .degrees(rotate)).effectValue(size: size))
    }

    /// Around a horizontal and a vertical line through the centre, seen from 576 points away.
    private func inDepth(x: CGFloat, y: CGFloat) -> ProjectionTransform {
        var turn = CATransform3DIdentity
        turn.m34 = -1 / 576
        turn = CATransform3DRotate(turn, x * .pi / 180, 1, 0, 0)
        turn = CATransform3DRotate(turn, y * .pi / 180, 0, 1, 0)
        turn = CATransform3DTranslate(turn, -size.width / 2, -size.height / 2, 0)
        return ProjectionTransform(turn)
            .concatenating(ProjectionTransform(CGAffineTransform(translationX: size.width / 2, y: size.height / 2)))
    }

    @Test(arguments: [(1, 1, 0), (1.5, 1.5, 0), (1, -1, 36), (0.4, 1.2, -75), (1, 1, 725)] as [(CGFloat, CGFloat, Double)])
    func scalesThenTurnsAsSwiftUIDoes(scaleX: CGFloat, scaleY: CGFloat, rotate: Double) {
        let effect = NodeTurnEffect(scaleX: scaleX, scaleY: scaleY, rotate: rotate)
        #expect(isSame(effect.effectValue(size: size), chain(scaleX: scaleX, scaleY: scaleY, rotate: rotate)))
    }

    @Test(arguments: [(30, 0), (0, -60), (25, 140)] as [(CGFloat, CGFloat)])
    func turnsInDepthAfterThat(x: CGFloat, y: CGFloat) {
        let effect = NodeTurnEffect(scaleX: 1.2, scaleY: 0.8, rotate: 20, rotateX: x, rotateY: y)
        #expect(isSame(effect.effectValue(size: size), chain(scaleX: 1.2, scaleY: 0.8, rotate: 20).concatenating(inDepth(x: x, y: y))))
    }

    @Test func leansOverBeforeItTurns() {
        let effect = NodeTurnEffect(scaleX: 2, rotate: 90, skewX: 45)
        // 40 above the centre leans 40 to the left (45 degrees), which
        // scales to 80, and then the whole turns a quarter clockwise.
        let top = CGPoint(x: 60, y: 0).applying(effect.effectValue(size: size))
        #expect(abs(top.x - 100) < 1e-6 && abs(top.y - -40) < 1e-6)

        let side = CGPoint(x: 120, y: 40).applying(NodeTurnEffect(skewY: 45).effectValue(size: size))
        #expect(abs(side.x - 120) < 1e-6 && abs(side.y - 100) < 1e-6)
    }

    @Test func looksDeeperFromCloserBy() {
        func height(_ distance: CGFloat) -> CGFloat {
            let effect = NodeTurnEffect(rotateY: 40, distance: distance).effectValue(size: size)
            return CGPoint(x: 0, y: 80).applying(effect).y - CGPoint(x: 0, y: 0).applying(effect).y
        }
        #expect(abs(height(200) - 80) > abs(height(576) - 80))
    }

    @Test func goesAroundItsOrigin() {
        let effect = NodeTurnEffect(scaleX: 2, scaleY: 3, rotate: 90, rotateY: 40, origin: .bottomTrailing)
        let corner = CGPoint(x: 120, y: 80).applying(effect.effectValue(size: size))
        #expect(abs(corner.x - 120) < 1e-6 && abs(corner.y - 80) < 1e-6)

        let scaled = NodeTurnEffect(scaleX: 2, scaleY: 2, origin: .topLeading).effectValue(size: size)
        #expect(CGPoint(x: 60, y: 40).applying(scaled) == CGPoint(x: 120, y: 80))
    }

    /// SwiftUI would draw it as if it had no transform at all.
    @Test(arguments: [
        NodeTurnEffect(scaleX: 0, scaleY: 0), NodeTurnEffect(scaleX: 0, rotate: 30), NodeTurnEffect(scaleY: 0),
        NodeTurnEffect(rotateX: 90), NodeTurnEffect(rotateY: -90), NodeTurnEffect(scaleX: 0, rotateX: 270, rotateY: 90),
    ])
    func neverFlattensToNothing(effect: NodeTurnEffect) {
        let transform = effect.effectValue(size: size)
        let m = transform
        let determinant = m.m11 * (m.m22 * m.m33 - m.m23 * m.m32) - m.m12 * (m.m21 * m.m33 - m.m23 * m.m31)
            + m.m13 * (m.m21 * m.m32 - m.m22 * m.m31)
        #expect(abs(determinant) > 1e-13)

        let points = corners(transform)
        let width = points.map(\.x).max()! - points.map(\.x).min()!
        let height = points.map(\.y).max()! - points.map(\.y).min()!
        #expect(min(width, height) < 0.1 || effect.rotate != 0)
    }

    @Test func leavesANodeAtRestAlone() {
        #expect(isSame(NodeTurnEffect().effectValue(size: size), ProjectionTransform()))
    }

    @Test func animatesEveryPart() {
        let effect = NodeTurnEffect(scaleX: 2, scaleY: 3, rotate: 4, rotateX: 5, rotateY: 6, skewX: 7, skewY: 8)
        var other = NodeTurnEffect()
        other.animatableData = effect.animatableData
        #expect([other.scaleX, other.scaleY, other.rotateX, other.rotateY] == [2, 3, 5, 6])
        #expect([other.skewX, other.skewY] == [7, 8])
        #expect(other.rotate == 4)
    }
}
