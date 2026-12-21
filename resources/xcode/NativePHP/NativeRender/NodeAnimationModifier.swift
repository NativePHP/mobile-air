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
///   - `rotate`           (degrees, or `__sv:` ref).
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
    let style: NodeStyle?
    let props: GenericProps

    @State private var loopActive = false
    private let store = SharedValueStore.shared

    func body(content: Content) -> some View {
        let durationMs = props.getFloat("animate-duration", default: 0)
        let loop = props.getBool("animate-loop")
        let translateX = resolveTransform("translate-x", literal: CGFloat(props.getFloat("translate-x", default: 0)))
        let translateY = resolveTransform("translate-y", literal: CGFloat(props.getFloat("translate-y", default: 0)))
        let scale      = resolveTransform("scale",       literal: CGFloat(props.getFloat("scale",       default: 1)))
        let rotate     = Double(resolveTransform("rotate", literal: CGFloat(props.getFloat("rotate", default: 0))))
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
        let hasTransform = translateX != 0 || translateY != 0
            || scale != 1 || rotate != 0
        let hasSharedBinding = bound("translate-x") || bound("translate-y")
            || bound("scale") || bound("rotate") || bound("opacity")

        // Fast path — nothing animatable, no transform, no binding.
        guard animate || hasTransform || hasSharedBinding else {
            return AnyView(content)
        }

        // Loop mode oscillates between identity and configured.
        // Bindings are NOT looped — they ride the shared value directly.
        let useTarget = loop ? loopActive : true
        let appliedTx     = bound("translate-x") ? translateX : (useTarget ? translateX : 0)
        let appliedTy     = bound("translate-y") ? translateY : (useTarget ? translateY : 0)
        let appliedScale  = bound("scale")       ? scale      : (useTarget ? scale      : 1.0)
        let appliedRotate = bound("rotate")      ? rotate     : (useTarget ? rotate     : 0.0)
        let appliedOpacity = bound("opacity")    ? opacity    : (useTarget ? opacity    : 1.0)

        let snapshot = AnimatableSnapshot(
            opacity: appliedOpacity,
            translateX: appliedTx,
            translateY: appliedTy,
            scale: appliedScale,
            rotate: appliedRotate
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

        let view = content
            .opacity(applyOpacity ? appliedOpacity : 1.0)
            .scaleEffect(appliedScale)
            .rotationEffect(.degrees(appliedRotate))
            .offset(x: appliedTx, y: appliedTy)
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

        return AnyView(view)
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
    let scale: CGFloat
    let rotate: Double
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

    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    static let animation: Animation = .spring(response: 0.35, dampingFraction: 0.9)

    func body(content: Content) -> some View {
        content.animation(reduceMotion ? nil : Self.animation, value: signature)
    }
}
