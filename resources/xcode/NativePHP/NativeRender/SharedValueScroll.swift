import SwiftUI
import UIKit

/// Has the shared values an element binds with `scroll-x` and `scroll-y`
/// follow its scroll position, in points from the start of the content.
/// Below 0 while it's pulled past that. For any scroll view or list.
///
/// It goes the other way too: a motion PHP starts on the value scrolls the
/// view along, until it is done or a finger takes the view over.
///
/// Android twin: `ui/nativerender/SharedValueScroll.kt`.
struct SharedValueScrollModifier: ViewModifier {
    let xId: Int
    let yId: Int

    @State private var scroller = Scroller()

    init(node: NativeUINode) {
        xId = node.props.getInt("scroll_x")
        yId = node.props.getInt("scroll_y")
    }

    /// Where the view is, and how far it can go.
    private struct Position: Equatable {
        var point = CGPoint.zero
        var end = CGPoint.zero
    }

    func body(content: Content) -> some View {
        content
            .onScrollGeometryChange(for: Position.self) { [tracks = xId > 0 || yId > 0] geometry in
                guard tracks else { return Position() }
                let insets = geometry.contentInsets
                return Position(
                    point: CGPoint(x: geometry.contentOffset.x + insets.leading, y: geometry.contentOffset.y + insets.top),
                    end: CGPoint(
                        x: max(0, geometry.contentSize.width + insets.leading + insets.trailing - geometry.containerSize.width),
                        y: max(0, geometry.contentSize.height + insets.top + insets.bottom - geometry.containerSize.height)
                    )
                )
            } action: { _, position in
                scroller.end = position.end
                scroller.moved(to: position.point, x: xId, y: yId)
            }
            .onScrollPhaseChange { _, phase in
                if phase == .tracking || phase == .interacting { scroller.takenOver(x: xId, y: yId) }
            }
            .onChange(of: [xId, yId]) { scroller.publish(x: xId, y: yId) }
            .background {
                if xId > 0 || yId > 0 { Follower(xId: xId, yId: yId, scroller: scroller) }
            }
    }

    /// Reads the values, so that a frame of them runs this small body and
    /// nothing else.
    private struct Follower: View {
        let xId: Int
        let yId: Int
        let scroller: Scroller

        var body: some View {
            let store = SharedValueStore.shared
            Anchor(scroller: scroller)
                .onChange(of: xId > 0 ? store.current(xId) : nil) { _, value in
                    if let value { scroller.follow(value, of: xId, along: \.x) }
                }
                .onChange(of: yId > 0 ? store.current(yId) : nil) { _, value in
                    if let value { scroller.follow(value, of: yId, along: \.y) }
                }
                .accessibilityHidden(true)
                .allowsHitTesting(false)
        }
    }

    /// Moves UIKit's scroll view, which is under SwiftUI's own and its lists
    /// alike. SwiftUI itself can only move the former.
    final class Scroller {
        weak var anchor: UIView?
        private weak var found: UIScrollView?
        var end = CGPoint.zero
        /// Where it was last, for a value that is bound later.
        private var point = CGPoint.zero
        /// Where a motion has put it, nil on an axis that has none.
        private var driven: (x: CGFloat?, y: CGFloat?)

        /// The view has scrolled. If that is a motion's doing, the value is
        /// ahead already.
        func moved(to point: CGPoint, x: Int, y: Int) {
            self.point = point
            if x > 0, !Self.isNear(point.x, driven.x) { set(point.x, x); driven.x = nil }
            if y > 0, !Self.isNear(point.y, driven.y) { set(point.y, y); driven.y = nil }
        }

        func publish(x: Int, y: Int) {
            if x > 0 { set(point.x, x) }
            if y > 0 { set(point.y, y) }
        }

        /// A finger is on the view: a motion that moves it ends here.
        func takenOver(x: Int, y: Int) {
            if driven.x != nil { set(point.x, x) }
            if driven.y != nil { set(point.y, y) }
            driven = (nil, nil)
        }

        func follow(_ value: CGFloat, of id: Int, along axis: WritableKeyPath<CGPoint, CGFloat>) {
            let isX = axis == \.x
            let last = (isX ? driven.x : driven.y) ?? point[keyPath: axis]
            // The view's own scrolling, come back.
            guard abs(value - last) > 0.01, let view = scrollView() else { return }

            let target = min(max(value, 0), end[keyPath: axis])
            if isX { driven.x = target } else { driven.y = target }

            var offset = view.contentOffset
            offset[keyPath: axis] = target - (isX ? view.adjustedContentInset.left : view.adjustedContentInset.top)
            view.setContentOffset(offset, animated: false)

            // There is no more to scroll, so the motion ends with it.
            if abs(target - value) > 0.5 { set(target, id) }
        }

        private func set(_ value: CGFloat, _ id: Int) {
            SharedValueStore.shared.set(value, for: id)
        }

        /// A scroll view stops on whole pixels.
        private static func isNear(_ a: CGFloat, _ b: CGFloat?) -> Bool {
            b.map { abs(a - $0) < 1 } ?? false
        }

        /// The one behind which the anchor lies: of those that cover it, the
        /// smallest, and of equal ones the outermost.
        private func scrollView() -> UIScrollView? {
            if let found, found.window != nil { return found }
            guard let anchor, let window = anchor.window else { return nil }
            let place = anchor.convert(anchor.bounds, to: window).insetBy(dx: 1, dy: 1)

            var ancestor = anchor.superview
            while let view = ancestor {
                let candidates = Self.scrollViews(in: view).filter { $0.convert($0.bounds, to: window).contains(place) }
                let smallest = candidates.enumerated().min {
                    let (a, b) = ($0.element.bounds, $1.element.bounds)
                    return (a.width * a.height, $0.offset) < (b.width * b.height, $1.offset)
                }
                if let smallest { found = smallest.element; return smallest.element }
                ancestor = view.superview
            }
            return nil
        }

        private static func scrollViews(in view: UIView) -> [UIScrollView] {
            view.subviews.flatMap { ([$0 as? UIScrollView].compactMap { $0 }) + scrollViews(in: $0) }
        }
    }

    /// Lies behind the scroll view, to find it from.
    private struct Anchor: UIViewRepresentable {
        let scroller: Scroller

        func makeUIView(context: Context) -> UIView {
            let view = UIView()
            view.isUserInteractionEnabled = false
            scroller.anchor = view
            return view
        }

        func updateUIView(_ view: UIView, context: Context) {
            scroller.anchor = view
        }
    }
}
