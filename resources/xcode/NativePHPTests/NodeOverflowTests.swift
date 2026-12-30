import Testing
@testable import NativePHP

@MainActor
struct NodeOverflowTests {

    private func node(_ type: String = "column", overflow: Int, radius: Float = 0, onPress: Int = 0, onLongPress: Int = 0) -> NativeUINode {
        NativeUINode(id: 1, type: type,
                     layout: NodeLayout.empty.applying(["overflow": overflow]),
                     style: NodeStyle(bgColor: 0, borderRadius: radius, borderWidth: 0, borderColor: 0, opacity: 1, elevation: 0),
                     props: GenericProps(), onPress: onPress, onLongPress: onLongPress, children: [])
    }

    @Test func overflowHiddenClipsASquareNode() {
        #expect(NodeDecorations(node(overflow: 1)).contains(.clip))
    }

    @Test func aSquareNodeWithoutItDoesNotClip() {
        #expect(!NodeDecorations(node(overflow: 0)).contains(.clip))
    }

    @Test(arguments: ["column", "row", "stack", "pressable", "gesture_area", "sticky_header"])
    func aRoundedBoxClipsOnlyWithIt(type: String) {
        #expect(!NodeDecorations(node(type, overflow: 0, radius: 12)).contains(.clip))
        #expect(NodeDecorations(node(type, overflow: 1, radius: 12)).contains(.clip))
    }

    @Test(arguments: [(7, 0), (0, 7)])
    func aRoundedBoxThatTakesATapClips(onPress: Int, onLongPress: Int) {
        #expect(NodeDecorations(node(overflow: 0, radius: 12, onPress: onPress, onLongPress: onLongPress)).contains(.clip))
    }

    @Test func aBoundRadiusCountsAsRoundedAtZero() {
        #expect(NodeDecorations.isRounded(style: nil, props: GenericProps(["border-radius_sv": "radius"])))
    }

    @Test func aRoundedImageClips() {
        #expect(NodeDecorations(node("image", overflow: 0, radius: 12)).contains(.clip))
    }

    @Test func aScrollViewsOverflowAddsNoClip() {
        #expect(!NodeDecorations(node(overflow: 2)).contains(.clip))
    }
}
