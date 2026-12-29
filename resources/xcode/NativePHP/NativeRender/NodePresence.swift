import SwiftUI

/// How a node looks while it isn't quite there, for `enter` and `exit`: a few
/// looks along the way, from the first (0) to the last (1). `enter` ends, and
/// `exit` begins, with the node as it is.
///
/// PHP makes them, out of an effect it knows by name or one of your own
/// (`Presence.php`). On the wire they are rows of numbers behind the names
/// they go by: `opacity,translate-y;0,0,24;1,1,0`.
///
/// Android twin: `ui/nativerender/NodePresence.kt`.
struct NodePresence: Equatable {
    /// What can be different about a node.
    struct Look: Equatable {
        var opacity: Double = 1
        var translateX: Double = 0
        var translateY: Double = 0
        /// In parts of the node's own size.
        var shiftX: Double = 0
        var shiftY: Double = 0
        var scale: Double = 1
        var scaleX: Double = 1
        var scaleY: Double = 1
        var rotate: Double = 0
        var rotateX: Double = 0
        var rotateY: Double = 0
        var skewX: Double = 0
        var skewY: Double = 0
    }

    private static let parts: [String: WritableKeyPath<Look, Double>] = [
        "opacity": \.opacity,
        "translate-x": \.translateX, "translate-y": \.translateY, "shift-x": \.shiftX, "shift-y": \.shiftY,
        "scale": \.scale, "scale-x": \.scaleX, "scale-y": \.scaleY,
        "rotate": \.rotate, "rotate-x": \.rotateX, "rotate-y": \.rotateY,
        "skew-x": \.skewX, "skew-y": \.skewY,
    ]

    /// Only a fade, for Reduce Motion.
    static let fadeIn = NodePresence("opacity;0,0;1,1")!
    static let fadeOut = NodePresence("opacity;0,1;1,0")!

    private let names: [WritableKeyPath<Look, Double>?]
    private let rows: [(time: Double, numbers: [Double])]

    static func == (lhs: NodePresence, rhs: NodePresence) -> Bool {
        lhs.names == rhs.names && lhs.rows.elementsEqual(rhs.rows) { $0.time == $1.time && $0.numbers == $1.numbers }
    }

    /// nil for one it can't read. A part it doesn't know, from PHP code newer
    /// than the shell, stays as it is.
    init?(_ wire: String) {
        let lines = wire.split(separator: ";").map { $0.split(separator: ",") }
        guard lines.count >= 3, let first = lines.first else { return nil }

        names = first.map { Self.parts[String($0)] }
        rows = lines.dropFirst().compactMap { line in
            let numbers = line.compactMap { Double($0) }
            guard numbers.count == first.count + 1 else { return nil }
            return (numbers[0], Array(numbers.dropFirst()))
        }
        guard rows.count == lines.count - 1 else { return nil }
    }

    /// `progress` is 0 at the first row and 1 at the last. An easing that
    /// goes past either carries on along the same line.
    func look(at progress: Double) -> Look {
        let after = rows.indices.dropFirst().first { progress < rows[$0].time } ?? rows.count - 1
        let (from, to) = (rows[after - 1], rows[after])
        let part = to.time > from.time ? (progress - from.time) / (to.time - from.time) : 1

        var look = Look()
        for (index, name) in names.enumerated() {
            if let name { look[keyPath: name] = from.numbers[index] + part * (to.numbers[index] - from.numbers[index]) }
        }
        return look
    }

    /// Shows a node at some point along the way.
    struct Along: ViewModifier, Animatable {
        let presence: NodePresence?
        var progress: Double

        var animatableData: Double {
            get { progress }
            set { progress = newValue }
        }

        func body(content: Content) -> some View {
            let look = presence?.look(at: progress) ?? Look()
            content
                .modifier(Displacement(look: look))
                .opacity(min(max(look.opacity, 0), 1))
        }
    }

    private struct Displacement: GeometryEffect {
        let look: Look

        func effectValue(size: CGSize) -> ProjectionTransform {
            NodeTurnEffect(
                scaleX: look.scale * look.scaleX, scaleY: look.scale * look.scaleY,
                rotate: look.rotate, rotateX: look.rotateX, rotateY: look.rotateY,
                skewX: look.skewX, skewY: look.skewY
            )
            .effectValue(size: size)
            .concatenating(ProjectionTransform(CGAffineTransform(
                translationX: look.translateX + look.shiftX * size.width,
                y: look.translateY + look.shiftY * size.height
            )))
        }
    }

    /// Takes a node that SwiftUI removes out. SwiftUI times a removal by the
    /// change that caused it, and a frame from PHP isn't an animated one, so
    /// the transition brings its own animation. The nodes that stay go
    /// straight to their new places.
    struct Exit: Transition {
        let presence: NodePresence
        let animation: Animation

        func body(content: Content, phase: TransitionPhase) -> some View {
            let isGone = phase == .didDisappear
            content
                .modifier(Along(presence: presence, progress: isGone ? 1 : 0))
                .animation(animation, value: isGone)
                // PHP no longer knows it, so a tap on it would do nothing
                // but keep one from what is behind it.
                .allowsHitTesting(!isGone)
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
    /// the same screen. nil for a screen that has just opened. What a
    /// container with `skip-enter` begins with counts as having been there.
    static func mark(_ new: NativeUINode, since old: NativeUINode?, skipping: Bool = false) {
        // The same node: nothing under it changed.
        if new === old { return }

        let before = old.map { Dictionary($0.children.map { ($0.id, $0) }, uniquingKeysWith: { first, _ in first }) }
        let skipping = old == nil && (skipping || new.props.getBool("skip_enter"))
        let stagger = TimeInterval(new.props.getFloat("stagger")) / 1000
        var added = 0

        for child in new.children {
            let previous = before?[child.id].flatMap { $0.type == child.type ? $0 : nil }

            if let previous {
                if child.arrival == nil { child.arrival = previous.arrival }
            } else if child.arrival == nil, !skipping, child.props.has("enter") {
                child.arrival = NodeArrival(delay: Double(added) * stagger)
                added += 1
            }

            mark(child, since: previous, skipping: skipping)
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
        let enter = presence("enter", reduced: .fadeIn)
        let exit = presence("exit", reduced: .fadeOut)

        content
            .modifier(NodePresence.Along(presence: enter, progress: entered ? 1 : 0))
            .onAppear {
                guard !entered else { return }
                node.arrival?.play()
                let delay = seconds("enter_delay", default: 0) + (node.arrival?.delay ?? 0)
                let (callback, id) = (node.props.getCallbackId("on_entered"), node.id)

                withAnimation(animation("enter", usually: 0.3).delay(delay)) {
                    entered = true
                } completion: {
                    if callback != 0 { NativeElementBridge.sendPressEvent(callback, nodeId: id) }
                }
            }
            // An element without `exit` leaves as it does without `enter`:
            // at once, or fading under `animate-layout`.
            .transition(.asymmetric(
                insertion: enter == nil ? .opacity : .identity,
                removal: exit.map {
                    AnyTransition(NodePresence.Exit(presence: $0, animation: animation("exit", usually: 0.2)))
                } ?? .opacity
            ))
    }

    private func presence(_ prop: String, reduced: NodePresence) -> NodePresence? {
        guard node.props.has(prop), let presence = Self.known[node.props.getString(prop)] else { return nil }
        return reduceMotion ? reduced : presence
    }

    private func animation(_ prop: String, usually: Double) -> Animation {
        let duration = seconds("\(prop)_duration", default: usually)
        return SharedValueEasing.named("\(prop)_easing", in: node.props)?.animation(duration: duration)
            ?? .easeInOut(duration: duration)
    }

    private func seconds(_ prop: String, default defaultValue: Double) -> Double {
        node.props.has(prop) ? Double(node.props.getFloat(prop)) / 1000 : defaultValue
    }

    /// An app uses a few of them, on many nodes. Main thread only.
    private static var known = Known()

    private struct Known {
        private var presences: [String: NodePresence?] = [:]

        subscript(wire: String) -> NodePresence? {
            mutating get {
                if let presence = presences[wire] { return presence }
                if presences.count >= 256 { presences.removeAll() }
                let presence = NodePresence(wire)
                presences[wire] = presence
                return presence
            }
        }
    }
}

// MARK: - Easings from PHP

extension SharedValueEasing {
    private static var known: [String: SharedValueEasing] = [:]

    /// The easing PHP wrote into a prop, nil without one. Main thread only.
    static func named(_ prop: String, in props: GenericProps) -> SharedValueEasing? {
        let json = props.getString(prop, default: "")
        if json.isEmpty { return nil }
        if let easing = known[json] { return easing }

        guard let raw = try? JSONSerialization.jsonObject(with: Data(json.utf8)) as? [String: Any],
              let easing = SharedValueEasing(raw) else { return nil }
        if known.count >= 256 { known.removeAll() }
        known[json] = easing
        return easing
    }

    func animation(duration: Double) -> Animation {
        switch self {
        case .bezier(let curve):
            return .timingCurve(curve[0], curve[1], curve[2], curve[3], duration: duration)
        case .table:
            return Animation(Timing(easing: self, duration: duration))
        }
    }

    /// For what SwiftUI has no curve for, such as a bounce.
    private struct Timing: CustomAnimation {
        let easing: SharedValueEasing
        let duration: Double

        func animate<V: VectorArithmetic>(value: V, time: TimeInterval, context: inout AnimationContext<V>) -> V? {
            time >= duration ? nil : value.scaled(by: easing.value(at: time / duration))
        }
    }
}
