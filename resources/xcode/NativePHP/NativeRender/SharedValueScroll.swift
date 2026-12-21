import SwiftUI

/// Has the shared values an element binds with `scroll-x` and `scroll-y`
/// follow its scroll position, in points from the start of the content.
/// Below 0 while it's pulled past that. For any scroll view or list.
///
/// Android twin: `ui/nativerender/SharedValueScroll.kt`.
struct SharedValueScrollModifier: ViewModifier {
    let xId: Int
    let yId: Int

    /// Where it was last, for a value that is bound later.
    @State private var last = Position()

    private final class Position {
        var point = CGPoint.zero
    }

    init(node: NativeUINode) {
        xId = node.props.getInt("scroll_x")
        yId = node.props.getInt("scroll_y")
    }

    func body(content: Content) -> some View {
        content
            .onScrollGeometryChange(for: CGPoint.self) { [tracks = xId > 0 || yId > 0] geometry in
                guard tracks else { return .zero }
                return CGPoint(
                    x: geometry.contentOffset.x + geometry.contentInsets.leading,
                    y: geometry.contentOffset.y + geometry.contentInsets.top
                )
            } action: { _, point in
                last.point = point
                publish()
            }
            .onChange(of: [xId, yId]) { publish() }
    }

    private func publish() {
        if xId > 0 { SharedValueStore.shared.set(last.point.x, for: xId) }
        if yId > 0 { SharedValueStore.shared.set(last.point.y, for: yId) }
    }
}
