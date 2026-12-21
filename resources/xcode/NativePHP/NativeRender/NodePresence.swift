import SwiftUI

/// How a node looks while it isn't quite there, for `enter` and `exit`.
/// `fade-*` moves a little while it fades, `slide-*` by the node's own size.
///
/// Android twin: `ui/nativerender/NodePresence.kt`.
enum NodePresence: String {
    case fade, zoom, bounce
    case fadeUp = "fade-up", fadeDown = "fade-down", fadeLeft = "fade-left", fadeRight = "fade-right"
    case slideUp = "slide-up", slideDown = "slide-down", slideLeft = "slide-left", slideRight = "slide-right"

    init?(_ prop: String, in props: GenericProps) {
        self.init(rawValue: props.getString(prop, default: ""))
    }

    private static let step: CGFloat = 24

    private var fades: Bool { !rawValue.hasPrefix("slide") }

    private var scale: CGFloat {
        switch self {
        case .zoom: return 0.5
        case .bounce: return 0.3
        default: return 1
        }
    }

    /// The way it moves, coming in or going out.
    private var direction: (x: CGFloat, y: CGFloat) {
        switch self {
        case .fadeUp, .slideUp: return (0, -1)
        case .fadeDown, .slideDown: return (0, 1)
        case .fadeLeft, .slideLeft: return (-1, 0)
        case .fadeRight, .slideRight: return (1, 0)
        case .fade, .zoom, .bounce: return (0, 0)
        }
    }

    func enterAnimation(duration: Double, delay: Double) -> Animation {
        let animation: Animation = self == .bounce
            ? .spring(duration: duration, bounce: 0.5)
            : .timingCurve(0.22, 1, 0.36, 1, duration: duration)
        return animation.delay(delay)
    }

    func exitAnimation(duration: Double) -> Animation {
        self == .bounce ? .timingCurve(0.36, 0, 0.66, -0.56, duration: duration) : .easeIn(duration: duration)
    }

    /// The node on its way in or out: `away` is 0 in its place, 1 before it
    /// came in or once it is gone.
    struct Look: ViewModifier {
        let effect: NodePresence
        let isLeaving: Bool
        let away: CGFloat

        func body(content: Content) -> some View {
            content
                .modifier(Displacement(effect: effect, isLeaving: isLeaving, away: away))
                .opacity(effect.fades ? 1 - away : 1)
        }
    }

    private struct Displacement: GeometryEffect {
        let effect: NodePresence
        let isLeaving: Bool
        var away: CGFloat

        var animatableData: CGFloat {
            get { away }
            set { away = newValue }
        }

        func effectValue(size: CGSize) -> ProjectionTransform {
            let offset = isLeaving ? away : -away
            let scale = 1 + (effect.scale - 1) * away
            let travel = effect.fades ? CGSize(width: NodePresence.step, height: NodePresence.step) : size
            let x = effect.direction.x * travel.width * offset + size.width * (1 - scale) / 2
            let y = effect.direction.y * travel.height * offset + size.height * (1 - scale) / 2
            return ProjectionTransform(CGAffineTransform(a: scale, b: 0, c: 0, d: scale, tx: x, ty: y))
        }
    }

    /// Takes a node that SwiftUI removes out. SwiftUI times a removal by the
    /// change that caused it, and a frame from PHP isn't an animated one, so
    /// the transition brings its own animation. The nodes that stay go
    /// straight to their new places.
    struct Exit: Transition {
        let effect: NodePresence
        let duration: Double

        func body(content: Content, phase: TransitionPhase) -> some View {
            let isGone = phase == .didDisappear
            content
                .modifier(Look(effect: effect, isLeaving: true, away: isGone ? 1 : 0))
                .animation(effect.exitAnimation(duration: duration), value: isGone)
        }
    }
}

/// When a node with `enter` was added to its screen. The next frames carry
/// it over, so that views SwiftUI builds again later, such as rows scrolled
/// back in, don't come in again.
final class NodeArrival {
    private static let patience: TimeInterval = 1

    /// Seconds after its siblings that were added in the same frame.
    let delay: TimeInterval
    private let time = ProcessInfo.processInfo.systemUptime
    private var played = false

    init(delay: TimeInterval) {
        self.delay = delay
    }

    /// Whether the node has yet to come in.
    var isPending: Bool {
        !played && ProcessInfo.processInfo.systemUptime - time < Self.patience
    }

    func play() {
        played = true
    }

    /// Notes which nodes under `new` weren't in `old`, the frame before on
    /// the same screen. nil for a screen that has just opened.
    static func mark(_ new: NativeUINode, since old: NativeUINode?) {
        // The same node: nothing under it changed.
        if new === old { return }

        let before = old.map { Dictionary($0.children.map { ($0.id, $0) }, uniquingKeysWith: { first, _ in first }) }
        let stagger = TimeInterval(new.props.getFloat("stagger")) / 1000
        var added = 0

        for child in new.children {
            let previous = before?[child.id].flatMap { $0.type == child.type ? $0 : nil }

            if let previous {
                if child.arrival == nil { child.arrival = previous.arrival }
            } else if child.arrival == nil, child.props.has("enter") {
                child.arrival = NodeArrival(delay: Double(added) * stagger)
                added += 1
            }

            mark(child, since: previous)
        }
    }
}

/// Plays a node's `enter` when it was just added, and its `exit` when
/// SwiftUI removes it. Under Reduce Motion both only fade.
struct NodePresenceModifier: ViewModifier {
    let node: NativeUINode

    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @State private var entered: Bool

    init(node: NativeUINode) {
        self.node = node
        _entered = State(initialValue: !(node.arrival?.isPending ?? false))
    }

    func body(content: Content) -> some View {
        let enter = effect("enter")
        let exit = effect("exit")

        content
            .modifier(NodePresence.Look(effect: enter ?? .fade, isLeaving: false, away: entered ? 0 : 1))
            .onAppear {
                guard !entered else { return }
                node.arrival?.play()
                let delay = seconds("enter_delay", default: 0) + (node.arrival?.delay ?? 0)
                let duration = seconds("enter_duration", default: enter == .bounce ? 0.5 : 0.3)
                withAnimation((enter ?? .fade).enterAnimation(duration: duration, delay: delay)) {
                    entered = true
                }
            }
            // An element without `exit` leaves as it does without `enter`:
            // at once, or fading under `animate-layout`.
            .transition(.asymmetric(
                insertion: enter == nil ? .opacity : .identity,
                removal: exit.map {
                    AnyTransition(NodePresence.Exit(effect: $0, duration: seconds("exit_duration", default: 0.2)))
                } ?? .opacity
            ))
    }

    private func effect(_ prop: String) -> NodePresence? {
        NodePresence(prop, in: node.props).map { reduceMotion ? .fade : $0 }
    }

    private func seconds(_ prop: String, default defaultValue: Double) -> Double {
        node.props.has(prop) ? Double(node.props.getFloat(prop)) / 1000 : defaultValue
    }
}
