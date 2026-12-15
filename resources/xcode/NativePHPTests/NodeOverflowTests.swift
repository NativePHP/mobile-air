import Testing
@testable import NativePHP

@MainActor
struct NodeOverflowTests {

    private func node(overflow: Int, radius: Float = 0) -> NativeUINode {
        NativeUINode(id: 1, type: "column",
                     layout: NodeLayout.empty.applying(["overflow": overflow]),
                     style: NodeStyle(bgColor: 0, borderRadius: radius, borderWidth: 0, borderColor: 0, opacity: 1, elevation: 0),
                     props: GenericProps(), onPress: 0, onLongPress: 0, children: [])
    }

    @Test func overflowHiddenClipsASquareNode() {
        #expect(NodeDecorations(node(overflow: 1)).contains(.clip))
    }

    @Test func aSquareNodeWithoutItDoesNotClip() {
        #expect(!NodeDecorations(node(overflow: 0)).contains(.clip))
    }

    @Test func aRoundedNodeClipsWithOrWithoutIt() {
        #expect(NodeDecorations(node(overflow: 0, radius: 12)).contains(.clip))
        #expect(NodeDecorations(node(overflow: 1, radius: 12)).contains(.clip))
    }

    @Test func aScrollViewsOverflowAddsNoClip() {
        #expect(!NodeDecorations(node(overflow: 2)).contains(.clip))
    }
}
