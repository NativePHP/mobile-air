import SwiftUI

// MARK: - Node Layout Modifier

/// Applies layout properties from a NativeUINode to a SwiftUI view.
/// Sets LayoutValueKeys for FlexContainer to read, and applies
/// padding/frame/aspectRatio modifiers directly.
struct NodeLayoutModifier: ViewModifier {
    let layout: NodeLayout?
    let availableWidth: CGFloat
    let availableHeight: CGFloat
    let safeAreaTop: CGFloat
    let safeAreaBottom: CGFloat
    /// Keeps the padding layer when the padding is zero, so the node can
    /// gain padding later without SwiftUI rebuilding what's under it. Nodes
    /// that keep state (`NativeUINode.keepsState`) need that; others save a
    /// layer.
    var alwaysPads = true
    /// Set for a node with a `width`, a `height` or padding bound to a shared value.
    var boundProps: GenericProps?

    /// Used for a node with a bound size or padding (see
    /// `ResolvedNodeView.laidOut`). Its content is cut off at the size, so a
    /// box that closes takes what is in it along.
    @ViewBuilder
    func body(content: Content) -> some View {
        if boundWidth == nil, boundHeight == nil {
            apply(to: content)
        } else {
            apply(to: content)
                .clipped()
                .allowsHitTesting(boundWidth != 0 && boundHeight != 0)
        }
    }

    private var boundWidth: CGFloat? { bound("width") }
    private var boundHeight: CGFloat? { bound("height") }

    private func bound(_ prop: String) -> CGFloat? {
        guard let boundProps else { return nil }
        let initial = CGFloat((prop == "width" ? layout?.width : layout?.height) ?? 0)
        return SharedValueStore.shared.bound(prop, in: boundProps, initial: initial).map { max(0, $0) }
    }

    private func padding(_ side: String, _ literal: Float?) -> CGFloat {
        let literal = CGFloat(literal ?? 0)
        guard let boundProps else { return literal }
        return SharedValueStore.shared.bound("padding-\(side)", in: boundProps, initial: literal).map { max(0, $0) } ?? literal
    }

    /// The same layers as `body`, put straight onto `content`.
    /// `ResolvedNodeView` uses this for every node, which saves SwiftUI a
    /// modifier level per node.
    func apply<V: View>(to content: V) -> some View {
        content
            // NOTE: LayoutValueKeys are set in NodeView.body (outermost level)
            // because keys set inside ViewModifier.body don't propagate to parent Layouts.
            // Base padding (explicit padding from PHP, no safe area).
            // Combined into a single EdgeInsets-based call so each NodeView
            // adds one _PaddingLayout to the SwiftUI graph instead of four,
            // and none when there's no padding (see `alwaysPads`).
            .nodeModifier(if: alwaysPads || hasPadding || boundProps != nil) {
                $0.padding(EdgeInsets(
                    top: padding("top", layout?.paddingTop),
                    leading: padding("left", layout?.paddingLeft),
                    bottom: padding("bottom", layout?.paddingBottom),
                    trailing: padding("right", layout?.paddingRight)
                ))
            }
            // Apply size constraints — single .frame() to avoid stacking proposal issues.
            // The frame sits outside the padding so sizes include it, like CSS
            // `box-sizing: border-box` and like Android: `min-h-12 py-3` is
            // 48pt tall, not 72.
            .frame(
                minWidth: minWidth ?? 0,
                idealWidth: fixedWidth,
                maxWidth: resolvedMaxWidth,
                minHeight: minHeight ?? 0,
                idealHeight: fixedHeight,
                maxHeight: resolvedMaxHeight,
                alignment: .topLeading
            )
            // Safe area as safeAreaPadding — view extends behind notch,
            // content insets below it, scrollable content flows under it.
            // Only for nodes that opt in (the unconditional version showed up
            // heavily in SafeAreaInsets.adjust during steady-state profiling).
            // safe_area encodes which edges to inset:
            //   0 = none, 1 = both (legacy), 2 = top only, 3 = bottom only
            // Top-only / bottom-only let a layout's wrapper free one edge so
            // a chrome bar (NavBar at top, TabBar at bottom) can extend its
            // bg through the corresponding system inset zone, while the
            // wrapper still handles the other edge for the screen content.
            .nodeModifier(if: layout?.safeArea != 0) {
                $0.safeAreaPadding(.top, (layout?.safeArea == 1 || layout?.safeArea == 2) ? safeAreaTop : 0)
                    .safeAreaPadding(.bottom, (layout?.safeArea == 1 || layout?.safeArea == 3) ? safeAreaBottom : 0)
            }
            // Aspect ratio
            .nodeModifier(if: aspectRatio != nil) {
                $0.aspectRatio(aspectRatio, contentMode: .fit)
            }
            // Hidden (`display: none`) is applied by `ResolvedNodeView`,
            // outside the style layer. See the note there.
    }

    /// For fill mode, set max=.infinity so the frame respects the parent's
    /// actual proposed cross axis (instead of forcing the full screen size).
    /// `fixedWidth` still returns `availableWidth` as the *ideal*, which keeps
    /// SwiftUI's ideal-size discovery sensible at the root, but nested w-full
    /// elements no longer overflow when their parent is narrower than the screen.
    private var resolvedMaxWidth: CGFloat {
        guard let l = layout else { return .infinity }

        let base: CGFloat
        if let boundWidth {
            base = boundWidth
        } else if l.widthMode == SizeMode.fill {
            base = .infinity
        } else if l.widthMode == SizeMode.percent, l.width > 0 {
            base = availableWidth * CGFloat(l.width) / 100
        } else if l.widthMode == SizeMode.fixed, l.width > 0 {
            base = CGFloat(l.width)
        } else {
            base = .infinity
        }

        // `max-w-*` clamps whatever the width mode resolved to rather than
        // being an alternative to it — `w-full max-w-[280px]` has to fill up
        // to 280, not fill unbounded. 0 means unset on the wire.
        return l.maxWidth > 0 ? min(base, CGFloat(l.maxWidth)) : base
    }

    private var resolvedMaxHeight: CGFloat {
        guard let l = layout else { return .infinity }

        let base: CGFloat
        if let boundHeight {
            base = boundHeight
        } else if l.heightMode == SizeMode.fill {
            base = .infinity
        } else if l.heightMode == SizeMode.percent, l.height > 0 {
            base = availableHeight * CGFloat(l.height) / 100
        } else if l.heightMode == SizeMode.fixed, l.height > 0 {
            base = CGFloat(l.height)
        } else {
            base = .infinity
        }

        return l.maxHeight > 0 ? min(base, CGFloat(l.maxHeight)) : base
    }

    private var hasPadding: Bool {
        guard let l = layout else { return false }
        return l.paddingTop != 0 || l.paddingRight != 0 || l.paddingBottom != 0 || l.paddingLeft != 0
    }

    private var aspectRatio: CGFloat? {
        guard let ratio = layout?.aspectRatio, ratio > 0, ratio.isFinite else { return nil }
        return CGFloat(ratio)
    }

    // MARK: - Size Resolution

    private var fixedWidth: CGFloat? {
        if let boundWidth { return boundWidth }
        guard let l = layout else { return nil }
        if l.widthMode == SizeMode.fixed, l.width > 0 { return CGFloat(l.width) }
        // FILL: don't set idealWidth — let SwiftUI use the parent's proposal
        // directly via the maxWidth=.infinity bound. Forcing idealWidth here
        // pulls nested w-full elements past their parent's actual width.
        // Percent mode: resolve as a fraction of the available parent width.
        // `l.width` is the percent numeric (e.g. 75 for "75%").
        if l.widthMode == SizeMode.percent, l.width > 0 {
            return availableWidth * CGFloat(l.width) / 100
        }
        return nil
    }

    private var fixedHeight: CGFloat? {
        if let boundHeight { return boundHeight }
        guard let l = layout else { return nil }
        if l.heightMode == SizeMode.fixed, l.height > 0 { return CGFloat(l.height) }
        // FILL: same reasoning as fixedWidth above.
        if l.heightMode == SizeMode.percent, l.height > 0 {
            return availableHeight * CGFloat(l.height) / 100
        }
        return nil
    }

    private var minWidth: CGFloat? {
        guard let l = layout, l.minWidth > 0 else { return nil }
        return CGFloat(l.minWidth)
    }

    private var minHeight: CGFloat? {
        guard let l = layout, l.minHeight > 0 else { return nil }
        return CGFloat(l.minHeight)
    }


}

// MARK: - Bound margins

/// Moves a node's margins along with the shared values bound to them. Its
/// container has already set the ones PHP sent aside, so this adds what they
/// have changed by since.
struct NodeMarginModifier: ViewModifier {
    static let props = ["margin-top_sv", "margin-right_sv", "margin-bottom_sv", "margin-left_sv"]

    let layout: NodeLayout?
    let props: GenericProps

    func body(content: Content) -> some View {
        content.padding(EdgeInsets(
            top: change("margin-top", layout?.marginTop),
            leading: change("margin-left", layout?.marginLeft),
            bottom: change("margin-bottom", layout?.marginBottom),
            trailing: change("margin-right", layout?.marginRight)
        ))
    }

    private func change(_ prop: String, _ literal: Float?) -> CGFloat {
        let literal = CGFloat(literal ?? 0)
        return (SharedValueStore.shared.bound(prop, in: props, initial: literal) ?? literal) - literal
    }
}

// MARK: - Measuring

/// Has the shared values a node names with `measure-width`, `-height`, `-x`
/// and `-y` follow its size, before its transforms, and its place on the
/// screen, in points.
///
/// Android twin: `nodeMeasure` in `ui/nativerender/NodeModifiers.kt`.
struct NodeMeasureModifier: ViewModifier {
    private let ids: [Int]

    /// nil for a node that names none.
    init?(props: GenericProps) {
        ids = ["measure_width", "measure_height", "measure_x", "measure_y"].map { props.getInt($0) }
        if ids.allSatisfy({ $0 <= 0 }) { return nil }
    }

    func body(content: Content) -> some View {
        content
            .onGeometryChange(for: CGRect.self) { [placed = ids[2] > 0 || ids[3] > 0] geometry in
                CGRect(origin: placed ? geometry.frame(in: .global).origin : .zero, size: geometry.size)
            } action: { frame in
                for (id, number) in zip(ids, [frame.width, frame.height, frame.minX, frame.minY]) where id > 0 {
                    SharedValueStore.shared.set(number, for: id)
                }
            }
    }
}
