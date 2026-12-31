import Testing
import SwiftUI
import UIKit
@testable import NativePHP

/// A `w-full max-w-*` child of a column: the cap leaves room over, and the
/// column's alignment (or the child's own) says where it goes.
@MainActor
struct FlexContainerCappedFillTests {

    @Test func itemsCenterCentresACappedChild() {
        let frame = childFrame(align: AlignItems.center, ["max_width": 200])
        #expect(frame.minX == 100)
        #expect(frame.width == 200)
    }

    @Test func itemsEndPutsACappedChildAtTheEnd() {
        let frame = childFrame(align: AlignItems.end, ["max_width": 200])
        #expect(frame.minX == 200)
        #expect(frame.width == 200)
    }

    @Test func withoutAnAlignmentACappedChildStaysAtTheStart() {
        let frame = childFrame(align: 0, ["max_width": 200])
        #expect(frame.minX == 0)
        #expect(frame.width == 200)
    }

    @Test func selfCenterCentresACappedChild() {
        let frame = childFrame(align: 0, ["max_width": 200, "align_self": AlignItems.center])
        #expect(frame.minX == 100)
        #expect(frame.width == 200)
    }

    @Test func marginsAreKeptOutOfTheRoomLeftOver() {
        // 400 - 40 of left margin leaves 360, so 160 over: 40 + 80.
        let frame = childFrame(align: AlignItems.center, ["max_width": 200, "margin": [0, 0, 0, 40]])
        #expect(frame.minX == 120)
        #expect(frame.width == 200)
    }

    @Test func aCapWiderThanTheColumnChangesNothing() {
        let frame = childFrame(align: AlignItems.center, ["max_width": 600])
        #expect(frame.minX == 0)
        #expect(frame.width == 400)
    }

    @Test func withoutACapTheChildStillFillsTheColumn() {
        let frame = childFrame(align: AlignItems.center, [:])
        #expect(frame.minX == 0)
        #expect(frame.width == 400)
    }

    private final class FrameBox {
        var frame = CGRect.null
    }

    /// Where a `w-full` child with the given layout is placed in a column
    /// 400pt wide.
    private func childFrame(align: Int, _ attributes: [String: Any]) -> CGRect {
        let layout = NodeLayout.empty
            .applying(["width": "fill"])
            .applying(attributes)
        let node = NativeUINode(id: 0, type: "column", layout: layout, style: nil, props: GenericProps(),
                                onPress: 0, onLongPress: 0, children: [])
        let box = FrameBox()
        let column = FlexContainer(direction: FlexDirection.column, align: align, childNodes: [node]) {
            GeometryReader { proxy in
                let _ = box.frame = proxy.frame(in: .named("column"))
                Color.clear
            }
            .frame(height: 30)
        }
        .frame(width: 400, height: 300)
        .coordinateSpace(name: "column")

        // Drawing it lays it out.
        _ = ImageRenderer(content: column).uiImage
        return box.frame
    }
}
