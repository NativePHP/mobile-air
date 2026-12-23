import SwiftUI

/// Applies animation + transform modifiers to a node.
///
/// Driven by props on the node:
///   - `animate-duration` (ms float, > 0 enables animations on state change).
///   - `animate-delay`    (ms float, start offset; staggers loop phase).
///   - `animate-easing`   (string).
///   - `animate-loop`     (bool — yoyo forever between identity and configured).
///   - `translate-x` / `translate-y` (points, or `__sv:` wire ref).
///   - `scale`            (uniform; 1.0 = identity, or `__sv:` ref).
///   - `scale-x` / `scale-y` (one axis, on top of `scale`).
///   - `rotate`           (degrees, or `__sv:` ref).
///   - `rotate-x` / `rotate-y` (degrees, with depth).
///   - `skew-x` / `skew-y` (degrees it leans over, before the others).
///   - `perspective`      (points the eye is away, for `rotate-x`/`-y`).
///   - `origin-x` / `origin-y` (what it scales and turns around, 0 to 1).
///
/// SharedValue bindings (`__sv:` wire refs in companion `{prop}_sv`
/// keys) take precedence over literal values when present. The
/// modifier observes the values it reads from `SharedValueStore`, so
/// per-frame updates from gestures and PHP's motions redraw only the
/// nodes bound to them — all on the UI thread.
///
/// Per-frame interpolation for STATE-CHANGE animations runs on iOS's
/// Core Animation render server (off the main thread). Gesture-driven
/// updates run on the main thread but at native cadence (sub-frame).
struct NodeAnimationModifier: ViewModifier {
    /// The transforms and where each leaves the node as it is.
    static let transforms: [(prop: String, binding: String, identity: Float)] = [
        ("translate-x", "translate-x_sv", 0), ("translate-y", "translate-y_sv", 0),
        ("scale", "scale_sv", 1), ("scale-x", "scale-x_sv", 1), ("scale-y", "scale-y_sv", 1),
        ("rotate", "rotate_sv", 0), ("rotate-x", "rotate-x_sv", 0), ("rotate-y", "rotate-y_sv", 0),
        ("skew-x", "skew-x_sv", 0), ("skew-y", "skew-y_sv", 0),
    ]

    let style: NodeStyle?
    let props: GenericProps
    let touch: NodeTouchModifier

    @State private var loopActive = false
    private let store = SharedValueStore.shared

    func body(content: Content) -> some View {
        let durationMs = props.getFloat("animate-duration", default: 0)
        let loop = props.getBool("animate-loop")
        let opacity: Double = {
            let ref = props.getString("opacity_sv", default: "")
            // Style opacity stays 1.0 when SV-bound (the collector routes
            // the binding through the prop bag). PHP's snapshot of the
            // value comes along, as it does for the transforms.
            let literal = style?.opacity ?? 1
            let snapshot = CGFloat(props.getFloat("opacity", default: Float(literal)))
            if !ref.isEmpty, let v = store.evaluate(ref, initial: snapshot) {
                return Double(v)
            }
            return Double(literal)
        }()

        let animate = durationMs > 0 || loop

        // Loop mode oscillates between identity and configured.
        // Bindings are NOT looped — they ride the shared value directly.
        let useTarget = loop ? loopActive : true
        func transform(_ prop: String, identity: Float = 0) -> CGFloat {
            if !useTarget, !bound(prop) { return CGFloat(identity) }
            return resolveTransform(prop, literal: CGFloat(props.getFloat(prop, default: identity)))
        }
        let scale = transform("scale", identity: 1)
        let snapshot = AnimatableSnapshot(
            opacity: useTarget || bound("opacity") ? opacity : 1,
            translateX: transform("translate-x"),
            translateY: transform("translate-y"),
            scaleX: scale * transform("scale-x", identity: 1),
            scaleY: scale * transform("scale-y", identity: 1),
            rotate: Double(transform("rotate")),
            rotateX: transform("rotate-x"),
            rotateY: transform("rotate-y"),
            skewX: transform("skew-x"),
            skewY: transform("skew-y")
        )
        let effectiveMs = durationMs > 0 ? durationMs : 600
        let baseAnim = animationFor(
            easing: props.getString("animate-easing", default: "ease-in-out"),
            durationMs: effectiveMs
        )
        // `animate-delay` offsets the start of the whole animation (the
        // delay is outside `repeatForever`, so loops stagger their phase
        // rather than pausing every cycle).
        let delaySec = Double(props.getFloat("animate-delay", default: 0)) / 1000.0
        let anim = (loop ? baseAnim.repeatForever(autoreverses: true) : baseAnim).delay(delaySec)

        // Opacity applies when:
        //   - this modifier is in animate mode (durationMs > 0 or loop), OR
        //   - opacity is shared-value-bound (driven by a gesture).
        // Otherwise leave it to NodeStyleModifier.
        let applyOpacity = animate || bound("opacity")

        // Runs on every frame of a bound value, so no `nodeModifier(if:)` in
        // here: SwiftUI rebuilds its list of views for one each time.
        let view = content
            .opacity(applyOpacity ? snapshot.opacity : 1.0)
            // Inside the transforms, so taps land where the node is drawn.
            // Outside the opacity, because SwiftUI sends no touches to
            // something at 0 and a faded-out node still takes them.
            .modifier(touch)
            .modifier(NodeTurnEffect(
                scaleX: snapshot.scaleX, scaleY: snapshot.scaleY,
                rotate: snapshot.rotate, rotateX: snapshot.rotateX, rotateY: snapshot.rotateY,
                skewX: snapshot.skewX, skewY: snapshot.skewY,
                distance: CGFloat(props.getFloat("perspective", default: Float(NodeTurnEffect.usualDistance))),
                origin: UnitPoint(
                    x: CGFloat(props.getFloat("origin-x", default: 0.5)),
                    y: CGFloat(props.getFloat("origin-y", default: 0.5))
                )
            ))
            .offset(x: snapshot.translateX, y: snapshot.translateY)
            .animation(animate ? anim : nil, value: snapshot)
            .onAppear {
                // Start the loop once this node has drawn at identity, so
                // the `.animation` above has a value to animate from. A
                // List row appears before its cell first draws, and a
                // flip one main-queue turn later can still land in that
                // first frame. Flip without withAnimation: its repeating
                // animation would also take any other change in that
                // update (an image elsewhere arriving and resizing) and
                // repeat it forever.
                guard loop, !loopActive else { return }
                NextFrame.run { loopActive = true }
            }

        return view
    }

    /// If a SharedValue binding is present for `prop`, evaluate it
    /// against the store. Otherwise return the literal. The literal is
    /// also the pre-seed value: PHP writes the SharedValue's current
    /// snapshot (formula already applied) alongside every `{prop}_sv`
    /// binding, so an id the store hasn't seen yet (fresh from a
    /// re-render) renders at that snapshot instead of 0.
    private func resolveTransform(_ prop: String, literal: CGFloat) -> CGFloat {
        let ref = props.getString("\(prop)_sv", default: "")
        if !ref.isEmpty, let v = store.evaluate(ref, initial: literal) {
            return v
        }
        return literal
    }

    private func bound(_ prop: String) -> Bool {
        !props.getString("\(prop)_sv", default: "").isEmpty
    }

    /// Delegates to the shared table in ScreenTransitions.swift so the
    /// easing vocabulary cannot drift between animation, content transitions
    /// and shared-element morphs.
    private func animationFor(easing: String, durationMs: Float) -> Animation {
        nativeEasedAnimation(easing, durationMs: Double(durationMs))
    }

    /// Runs a block once, on the next screen refresh. Nested so the name
    /// can't clash with a plugin's type in the same module.
    private final class NextFrame: NSObject {
        private let block: () -> Void
        private var link: CADisplayLink?

        private init(_ block: @escaping () -> Void) {
            self.block = block
        }

        static func run(_ block: @escaping () -> Void) {
            let next = NextFrame(block)
            let link = CADisplayLink(target: next, selector: #selector(fire))
            next.link = link
            link.add(to: .main, forMode: .common)
        }

        @objc private func fire() {
            link?.invalidate()
            link = nil
            block()
        }
    }
}

private struct AnimatableSnapshot: Equatable {
    let opacity: Double
    let translateX: CGFloat
    let translateY: CGFloat
    let scaleX: CGFloat
    let scaleY: CGFloat
    let rotate: Double
    let rotateX: CGFloat
    let rotateY: CGFloat
    let skewX: CGFloat
    let skewY: CGFloat
}

/// Leans a view over, scales it, then turns it, all around `origin`. In one effect rather
/// than SwiftUI's own for each, because every effect in the chain costs a
/// moving node time on every frame.
///
/// `rotateX` and `rotateY` turn it in depth, in degrees, usually seen from as far
/// away as Compose's camera is (8 inches of 72 points), so both platforms
/// draw the same depth.
struct NodeTurnEffect: GeometryEffect {
    static let usualDistance: CGFloat = 576

    var scaleX: CGFloat = 1
    var scaleY: CGFloat = 1
    var rotate: Double = 0
    var rotateX: CGFloat = 0
    var rotateY: CGFloat = 0
    var skewX: CGFloat = 0
    var skewY: CGFloat = 0
    var distance: CGFloat = usualDistance
    var origin: UnitPoint = .center

    typealias Pair = AnimatablePair<CGFloat, CGFloat>

    var animatableData: AnimatablePair<AnimatablePair<Pair, Pair>, AnimatablePair<Double, Pair>> {
        get {
            AnimatablePair(
                AnimatablePair(Pair(scaleX, scaleY), Pair(skewX, skewY)),
                AnimatablePair(rotate, Pair(rotateX, rotateY))
            )
        }
        set {
            (scaleX, scaleY) = (newValue.first.first.first, newValue.first.first.second)
            (skewX, skewY) = (newValue.first.second.first, newValue.first.second.second)
            rotate = newValue.second.first
            (rotateX, rotateY) = (newValue.second.second.first, newValue.second.second.second)
        }
    }

    /// SwiftUI leaves out a transform that flattens the view to nothing, and
    /// draws it at its full size. So a scale stops just short of 0, and a
    /// turn just short of edge-on, too thin to see.
    private static let least: CGFloat = 0.0001

    private static func visible(_ scale: CGFloat) -> CGFloat {
        abs(scale) < least ? least : scale
    }

    private static func angle(_ degrees: CGFloat) -> CGFloat {
        let angle = degrees * .pi / 180
        return abs(cos(angle)) < least ? angle + 2 * least : angle
    }

    func effectValue(size: CGSize) -> ProjectionTransform {
        let center = CGPoint(x: size.width * origin.x, y: size.height * origin.y)
        let flat = CGAffineTransform(translationX: -center.x, y: -center.y)
            .concatenating(CGAffineTransform(a: 1, b: tan(Self.angle(skewY)), c: tan(Self.angle(skewX)), d: 1, tx: 0, ty: 0))
            .concatenating(CGAffineTransform(scaleX: Self.visible(scaleX), y: Self.visible(scaleY)))
            .concatenating(CGAffineTransform(rotationAngle: rotate * .pi / 180))
        let back = CGAffineTransform(translationX: center.x, y: center.y)

        guard rotateX != 0 || rotateY != 0 else {
            return ProjectionTransform(flat.concatenating(back))
        }

        var depth = CATransform3DIdentity
        depth.m34 = -1 / max(1, distance)
        depth = CATransform3DRotate(depth, Self.angle(rotateX), 1, 0, 0)
        depth = CATransform3DRotate(depth, Self.angle(rotateY), 0, 1, 0)

        return ProjectionTransform(flat)
            .concatenating(ProjectionTransform(depth))
            .concatenating(ProjectionTransform(back))
    }
}

// MARK: - Layout animation

/// `animate-layout` on a container: animates a frame that adds, removes,
/// reorders, hides or shows nodes anywhere under it.
///
/// An implicit animation keyed on the subtree's `structureSignature`, so it
/// only runs for a frame that changes the subtree's shape. Everything that
/// frame changes under the container animates together: children found in
/// both frames (same id, which `native:key` keeps stable) move and resize to
/// their new frames, `FlexContainer` and the lazy stacks place them on the
/// way, and children that come or go take SwiftUI's default opacity
/// transition. A frame that only changes text or styling keeps the old
/// signature and isn't animated, as before.
///
/// Reduce Motion turns it off: the frame lands at once.
struct NodeLayoutAnimationModifier: ViewModifier {
    let signature: Int
    let props: GenericProps

    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    func body(content: Content) -> some View {
        content.animation(reduceMotion ? nil : animation, value: signature)
    }

    /// A spring, or what `layout-duration` and `layout-easing` ask for.
    private var animation: Animation {
        let animation = SharedValueEasing.named("layout_easing", in: props)?
            .animation(duration: Double(props.getFloat("layout_duration", default: 300)) / 1000)
            ?? .spring(response: 0.35, dampingFraction: 0.9)
        return animation.delay(Double(props.getFloat("layout_delay", default: 0)) / 1000)
    }
}
