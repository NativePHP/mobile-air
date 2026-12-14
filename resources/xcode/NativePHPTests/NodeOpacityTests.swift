import Testing
@testable import NativePHP

@MainActor
struct NodeOpacityTests {

    private let style = NodeStyle(bgColor: 0, borderRadius: 0, borderWidth: 0, borderColor: 0, opacity: 0.5, elevation: 0)

    private func node(_ props: [String: Any]) -> NativeUINode {
        NativeUINode(id: 1, type: "column", layout: nil, style: nil, props: GenericProps(props),
                     onPress: 0, onLongPress: 0, children: [])
    }

    @Test func darkOpacityZeroHidesTheNodeInTheDark() {
        #expect(NodeStyleModifier.opacity(style: style, props: GenericProps(["dark_opacity": Float(0)]), dark: true) == 0)
    }

    @Test func darkOpacityAppliesInTheDarkOnly() {
        let props = GenericProps(["dark_opacity": Float(0.25)])

        #expect(NodeStyleModifier.opacity(style: style, props: props, dark: true) == 0.25)
        #expect(NodeStyleModifier.opacity(style: style, props: props, dark: false) == 0.5)
    }

    @Test func aNodeWithoutDarkOpacityKeepsItsOwnInTheDark() {
        #expect(NodeStyleModifier.opacity(style: style, props: GenericProps(), dark: true) == 0.5)
        #expect(NodeStyleModifier.opacity(style: nil, props: GenericProps(), dark: true) == 1)
    }

    @Test func darkOpacityZeroAddsTheOpacityLayer() {
        #expect(NodeDecorations(node(["dark_opacity": Float(0)])).contains(.opacity))
        #expect(!NodeDecorations(node([:])).contains(.opacity))
    }
}
