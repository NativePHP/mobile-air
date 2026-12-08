import SwiftUI
import UIKit

/// Marks a node as a shared element so a morph can find it.
///
/// Identity is the element's `ref` — the same handle used for test targeting.
/// Two screens naming an element the same thing morph it between them during a
/// `morph` navigation. A ref that exists only as a test handle and
/// must never travel opts out with `morph="none"`.
///
/// This modifier does NOT animate anything. The flight itself is rendered by
/// `HeroFlightOverlay`, above both screens, from frames collected here — see
/// `HeroFlightStore` for why SwiftUI needs the element lifted out of the screen
/// layers rather than animated in place.
///
/// Its jobs:
///   - **Anchor** the element, so the store can ask where it is drawn at the
///     moment a morph leaves from it (`HeroAnchorView`).
///   - **Report** the element's frame while a flight is waiting to land on it.
///   - **Hide** the element while its copy is in transit, so the real one does
///     not double-draw beneath the overlay or leave a ghost at the origin.
///
/// The element's frame is NOT tracked the rest of the time. Tracking a global
/// frame makes SwiftUI work out every tracked element's position again on
/// every frame of a scroll, and refs are common (every test handle is one).
/// On a shop home screen with ~30 refs, that tracking was about a quarter of
/// the CPU spent scrolling. A morph only needs to know where an element was
/// at the instant it leaves, so the store measures the anchor then, and
/// SwiftUI only reports frames for the few refs a flight is waiting on.
///
/// Motion is shaped by props read on the far side, in the store:
///   - `morph`          — frame (default) | position | size | none
///   - `morph_duration` — ms; overrides the shared 350ms morph pace
///   - `morph_easing`   — linear / ease-in / ease-out / ease-in-out / spring
struct NodeHeroModifier: ViewModifier {
    let props: GenericProps

    @Environment(\.heroIsOutgoing) private var isOutgoing
    @Environment(\.heroIsFlyingCopy) private var isFlyingCopy
    @Environment(\.heroScreen) private var screen
    @ObservedObject private var store = HeroFlightStore.shared

    func body(content: Content) -> some View {
        let ref = props.getString("ref", default: "")
        let mode = props.getString("morph", default: "frame")

        // Fast path — the overwhelming majority of nodes carry no ref at all.
        guard !ref.isEmpty, mode != "none" else {
            return AnyView(content)
        }

        // The overlay's own copy renders through this same modifier. It must
        // stay visible — it IS the flight — and must not report its mid-air
        // position as the element's real geometry.
        guard !isFlyingCopy else {
            return AnyView(content)
        }

        // A ref is hidden from the moment a morph pairs it until its flight
        // lands, which is exactly when the store needs this element's frame
        // as SwiftUI lays it out.
        let inFlight = store.hidden.contains(ref)

        return AnyView(
            content
                .opacity(inFlight ? 0 : 1)
                // Both live in the background so that adding or removing the
                // frame tracking never changes the type of `content`'s branch,
                // which would rebuild the element and everything inside it.
                .background {
                    HeroAnchor(ref: ref, screen: screen, isOutgoing: isOutgoing)
                    if inFlight {
                        Color.clear
                            .onGeometryChange(for: CGRect.self) { proxy in
                                proxy.frame(in: .global)
                            } action: { rect in
                                store.report(ref: ref, rect: rect, isOutgoing: isOutgoing, screen: screen)
                            }
                    }
                }
        )
    }
}

/// Puts a `HeroAnchorView` behind a ref'd element.
private struct HeroAnchor: UIViewRepresentable {
    let ref: String
    let screen: String?
    let isOutgoing: Bool

    func makeUIView(context: Context) -> HeroAnchorView {
        HeroAnchorView()
    }

    func updateUIView(_ view: HeroAnchorView, context: Context) {
        view.ref = ref
        view.screen = screen
        view.isOutgoing = isOutgoing
    }
}

/// An empty view the size of a ref'd element, which the store measures when
/// a morph needs to know where the element is drawn.
///
/// A UIKit view rather than SwiftUI geometry because it can be asked on
/// demand: a scroll carries it along with the element at no cost, and
/// nothing runs until the store reads `drawnFrame`. Registered with the store
/// only while it is in a window.
final class HeroAnchorView: UIView {
    var ref = ""
    var screen: String?
    var isOutgoing = false

    override init(frame: CGRect) {
        super.init(frame: frame)
        isUserInteractionEnabled = false
        isAccessibilityElement = false
        accessibilityElementsHidden = true
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) is not supported")
    }

    override func didMoveToWindow() {
        super.didMoveToWindow()
        HeroFlightStore.shared.anchorMoved(self)
    }

    /// Where the element is drawn right now, in window coordinates (the
    /// overlay's coordinate space), or nil when it is not in a window.
    ///
    /// Read from the presentation layers where there are any, so an element
    /// on a level UIKit is animating (a push or pop) is measured where it is
    /// on screen, not where the animation will leave it.
    var drawnFrame: CGRect? {
        guard let window, !bounds.isEmpty else { return nil }
        if let presented = layer.presentation(), let windowLayer = window.layer.presentation() {
            return presented.convert(presented.bounds, to: windowLayer)
        }
        return convert(bounds, to: nil)
    }

    /// False when this view or one of its ancestors is hidden or fully
    /// transparent, so a covered copy of the same ref loses to a visible one.
    var isShowing: Bool {
        var view: UIView? = self
        while let current = view {
            if current.isHidden || current.alpha < 0.01 { return false }
            view = current.superview
        }
        return true
    }
}
