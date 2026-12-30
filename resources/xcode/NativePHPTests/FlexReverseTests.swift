import Testing
@testable import NativePHP

@MainActor
struct FlexReverseTests {

    /// A column holding children 1, 2 and 3, with the given props and justify-content.
    private func line(_ props: [String: Any], justify: Int = JustifyContent.start) -> NativeUINode {
        let layout = NodeLayout.empty.applying(["flex_direction": FlexDirection.row, "justify_content": justify])
        let generic = GenericProps(props)
        let children = (1...3).map {
            NativeUINode(id: $0, type: "text", layout: nil, style: nil, props: GenericProps(),
                         onPress: 0, onLongPress: 0, children: [])
        }
        return NativeUINode(id: 9, type: "column", layout: layout, style: nil, props: generic,
                            onPress: 0, onLongPress: 0, children: children,
                            variants: NodeVariant.parse(props: generic, baseLayout: layout, baseStyle: nil))
    }

    @Test func aReversedLineDrawsItsChildrenFromTheEnd() {
        let resolved = line(["flex_reverse": true]).resolved(forWidth: 390)

        #expect(resolved.children.map(\.id) == [3, 2, 1])
        #expect(resolved.layout?.justifyContent == JustifyContent.end)
        #expect(resolved.layout?.flexDirection == FlexDirection.row)
    }

    @Test func absoluteChildrenAndMenuItemsKeepTheirPlace() {
        let child = { (id: Int, type: String, layout: NodeLayout?) in
            NativeUINode(id: id, type: type, layout: layout, style: nil, props: GenericProps(),
                         onPress: 0, onLongPress: 0, children: [])
        }
        let absolute = NodeLayout.empty.applying(["position_type": PositionType.absolute])
        let menu = [child(5, "top_bar_action", nil), child(6, "top_bar_action", nil)]
        let node = line(["flex_reverse": true])
        let children = [child(4, "text", absolute)] + node.children + menu + [child(7, "text", absolute)]

        #expect(node.copy(children: children).resolved(forWidth: 390).children.map(\.id) == [4, 3, 2, 1, 5, 6, 7])
    }

    @Test func justifyStartAndEndSwapWhileTheOthersStay() {
        let justify = { (value: Int) in
            self.line(["flex_reverse": true], justify: value).resolved(forWidth: 390).layout?.justifyContent
        }

        #expect(justify(JustifyContent.end) == JustifyContent.start)
        #expect(justify(JustifyContent.center) == JustifyContent.center)
        #expect(justify(JustifyContent.spaceBetween) == JustifyContent.spaceBetween)
    }

    @Test func aReversedLineIsReversedOnceAndKeepsItsIdentity() {
        let node = line(["flex_reverse": true])
        let resolved = node.resolved(forWidth: 390)

        #expect(node.resolved(forWidth: 390) === resolved)
        #expect(resolved.resolved(forWidth: 390) === resolved)
        #expect(!resolved.props.has("flex_reverse"))
    }

    @Test func aReversedLineKeepsItsArrival() {
        let node = line(["flex_reverse": true])
        node.arrival = NodeArrival(delay: 0)

        #expect(node.resolved(forWidth: 390).arrival === node.arrival)
    }

    @Test func aPlainLineIsLeftAsItIs() {
        let node = line([:])

        #expect(node.resolved(forWidth: 390) === node)
    }

    @Test func aBreakpointReversesALine() {
        let node = line(["_variants": #"[{"min":768,"props":{"flex_reverse":true}}]"#])

        #expect(node.resolved(forWidth: 390).children.map(\.id) == [1, 2, 3])
        #expect(node.resolved(forWidth: 800).children.map(\.id) == [3, 2, 1])
    }

    @Test func aBreakpointUndoesAReversedLine() {
        let node = line(["flex_reverse": true, "_variants": #"[{"min":768,"props":{"flex_reverse":false}}]"#])

        #expect(node.resolved(forWidth: 390).children.map(\.id) == [3, 2, 1])
        #expect(node.resolved(forWidth: 800).children.map(\.id) == [1, 2, 3])
        #expect(node.resolved(forWidth: 800).layout?.justifyContent == JustifyContent.start)
    }
}
