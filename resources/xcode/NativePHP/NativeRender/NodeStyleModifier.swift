import SwiftUI
import UIKit

// MARK: - Node Style Modifier

/// Applies visual style properties from a NativeUINode to a SwiftUI view.
/// Handles background color, corner radius, border, shadow, glow, blur, opacity,
/// and dark mode overrides from dark_* props.
struct NodeStyleModifier: ViewModifier {
    let style: NodeStyle?
    let props: GenericProps
    /// Node type string (e.g. "button", "row"). Used to skip outer-frame
    /// effects when a plugin renderer handles them internally — currently
    /// only `glass`, but easy to extend.
    let nodeType: String
    /// `overflow-hidden`: cuts the content off at the edges without a radius too.
    var clipsOverflow = false
    /// Which of the layers below the node uses. A layer outside the set
    /// isn't built at all.
    let decorations: NodeDecorations

    /// Plugin element types whose own renderer applies the Liquid Glass
    /// material via `.buttonStyle(.glass)` / `.glassEffect(...)` etc. For
    /// these, the outer NodeStyleModifier must NOT also draw a glass plate
    /// behind the rectangular node frame — that produces a ghost rectangle
    /// behind the visible button capsule.
    static let glassHandledByRenderer: Set<String> = ["button", "chip", "badge"]
    @Environment(\.colorScheme) private var colorScheme

    func body(content: Content) -> some View {
        let dark = colorScheme == .dark
        let radius = cornerRadius
        let radii = cornerRadii
        let glassFlags = props.getInt("glass", default: 0)

        // Defer opacity to `NodeAnimationModifier` when:
        //   - `animate-duration > 0` (state-change transitions),
        //   - `animate-loop` is on (yoyo),
        //   - opacity is bound to a `SharedValue` (gesture-driven).
        // Otherwise multiplying would double-apply.
        let animateDuration = props.getFloat("animate-duration", default: 0)
        let animateLoop = props.getBool("animate-loop")
        let opacitySharedBound = !props.getString("opacity_sv", default: "").isEmpty
        let opacity = (animateDuration > 0 || animateLoop || opacitySharedBound)
            ? 1.0
            : Self.opacity(style: style, props: props, dark: dark)

        content
            // `bg-*` color sits BEHIND the content. When `glass` is also
            // set, the bg color is visible behind the glass and acts as
            // a tint — that's what you want for `bg-red-500 glass` to
            // produce tinted glass.
            .nodeModifier(if: decorations.contains(.fill)) {
                $0.modifier(FillModifier(
                    fill: backgroundFill(dark: dark),
                    radius: radius,
                    radii: radii,
                    roundsCorners: !decorations.contains(.clip) && NodeDecorations.isRounded(style: style, props: props)
                ))
            }
            // Corner clip BEFORE the glass. `.glassEffect(...)` renders into
            // its own effect layer and a `.clipShape` applied downstream of it
            // no longer reaches the view's own drawing: the glass plate came
            // out correctly rounded while the `bg-*` fill stayed a hard
            // rectangle. Verified on device — `rounded-full glass` drew a
            // circular plate behind a square fill. Clipping first rounds the
            // background and content; the glass below still takes its own
            // shape from the same radii, so tinted glass is unchanged.
            .nodeModifier(if: decorations.contains(.clip)) {
                $0.modifier(ClipRadiusModifier(radius: radius, radii: radii, alwaysClips: clipsOverflow || props.has("border-radius_sv")))
            }
            // Liquid Glass material — iOS 26+ real glass, iOS 18-25 falls
            // back to `.regularMaterial`. Applied AFTER background so the
            // optional bg color tints through. Shape inferred from the
            // element's borderRadius (rounded-full → Capsule, rounded-N →
            // RoundedRectangle, no rounded → Rectangle).
            .nodeModifier(if: decorations.contains(.glass)) {
                $0.modifier(GlassModifier(
                    flags: Self.glassHandledByRenderer.contains(nodeType) ? 0 : glassFlags,
                    cornerRadius: radius,
                    cornerRadii: radii,
                    opacity: CGFloat(props.getFloat("glass_opacity", default: 1))
                ))
            }
            // The border is built only when there is one. Inside the overlay,
            // so a node that keeps state (and so always has this layer) can
            // gain or lose a border without anything under it being rebuilt.
            .nodeModifier(if: decorations.contains(.border)) {
                $0.overlay {
                    if borderWidth > 0 {
                        borderOverlay(dark: dark, radius: radius)
                    }
                }
            }
            // Elevation `shadow-*` — black, y-offset cast (unchanged).
            .nodeModifier(if: decorations.contains(.shadow)) {
                $0.shadow(
                    color: shadowColor,
                    radius: shadowRadius,
                    x: 0,
                    y: shadowY
                )
            }
            // Colored `glow-*` — stacked zero-offset halos (Slice 1).
            .nodeModifier(if: decorations.contains(.glow)) {
                $0.modifier(GlowShadowModifier(
                    color: glowColor,
                    radius: glowRadius,
                    opacity: glowOpacity,
                    isBound: props.has("glow_radius_sv") || props.has("glow_opacity_sv")
                ))
            }
            // Tailwind `blur-*` — Gaussian softens the node's own pixels
            // (page-bg orbs). Props-bag radius in points.
            .nodeModifier(if: decorations.contains(.blur)) {
                $0.modifier(BlurFilterModifier(radius: blurRadius, isBound: props.has("blur_sv")))
            }
            .nodeModifier(if: decorations.contains(.opacity)) {
                $0.opacity(opacity)
            }
    }

    // MARK: - Background Color

    /// The node's background: a linear gradient when one is declared
    /// (`bg-gradient-to-* from-* via-* to-*`), otherwise the flat `bg-*` color.
    ///
    /// A gradient wins over `bg_color` — matching CSS, where `background-image`
    /// paints over `background-color`.
    ///
    /// Returned as a ShapeStyle, not a View: `.background(_ style:)` fills
    /// through the safe areas by default (`ignoresSafeAreaEdges: .all`), so a
    /// full-screen `bg-*` reaches under the status bar and a floating tab bar.
    /// The `.background(_ view:)` overload stops at the safe area, which left
    /// the platform default (black in dark mode) showing in those insets.
    private func backgroundFill(dark: Bool) -> AnyShapeStyle {
        if !props.has("bg_sv"), let gradient = linearGradient(dark: dark) {
            AnyShapeStyle(gradient)
        } else {
            AnyShapeStyle(backgroundColor(dark: dark))
        }
    }

    private func backgroundColor(dark: Bool) -> Color {
        if let bound = SharedValueStore.shared.boundColor("bg", in: props, initial: style?.bgColor ?? 0) {
            return colorFromARGB(bound)
        }
        let darkBg = dark ? props.getColor("dark_bg_color", default: 0) : 0
        let argb = darkBg != 0 ? darkBg : (style?.bgColor ?? 0)
        return colorFromARGB(argb)
    }

    // MARK: - Gradient

    /// Gradient props ride the props bag, not NodeStyle — the style block is a
    /// fixed-layout region of the packed binary node with no room for a
    /// variable-length stop list. `gradient_stops` is a comma-joined list of
    /// two or three `#AARRGGBB` values; `gradient_dx`/`gradient_dy` are the
    /// unit vector the gradient travels toward, in view space (y grows down).
    /// `dark_gradient_stops`, set when a stop is a theme token, replaces the
    /// list in dark mode, as `dark_bg_color` replaces the flat colour.
    private func linearGradient(dark: Bool) -> LinearGradient? {
        let darkRaw = dark ? props.getString("dark_gradient_stops", default: "") : ""
        let raw = darkRaw.isEmpty ? props.getString("gradient_stops", default: "") : darkRaw
        guard !raw.isEmpty else { return nil }

        var stops = raw.split(separator: ",").map { ColorParser.parse(String($0)) }
        guard stops.count >= 2 else { return nil }

        for (prop, index) in [("gradient_from", 0), ("gradient_via", 1), ("gradient_to", stops.count - 1)]
        where prop != "gradient_via" || stops.count == 3 {
            if let bound = SharedValueStore.shared.boundColor(prop, in: props, initial: stops[index]) {
                stops[index] = bound
            }
        }
        let colors = stops.map(colorFromARGB)

        let dx = CGFloat(props.getFloat("gradient_dx", default: 0))
        let dy = CGFloat(props.getFloat("gradient_dy", default: 1))

        // Tailwind's axis is a direction, not endpoints. Convert to the two
        // unit points SwiftUI wants by stepping half the vector either side of
        // center, so `to-t` runs bottom→top across the full height. Diagonals
        // (dx and dy both non-zero) land on the corners, as in CSS.
        let start = UnitPoint(x: 0.5 - dx / 2, y: 0.5 - dy / 2)
        let end = UnitPoint(x: 0.5 + dx / 2, y: 0.5 + dy / 2)

        return LinearGradient(colors: colors, startPoint: start, endPoint: end)
    }

    // MARK: - Corner Radius

    /// A prop that a shared value can be bound to.
    private func number(_ prop: String) -> CGFloat {
        SharedValueStore.shared.bound(prop, in: props) ?? CGFloat(props.getFloat(prop, default: 0))
    }

    private var cornerRadius: CGFloat {
        if let bound = SharedValueStore.shared.bound("border-radius", in: props, initial: CGFloat(style?.borderRadius ?? 0)) {
            return max(0, bound)
        }
        guard let s = style, s.borderRadius > 0 else { return 0 }
        return CGFloat(s.borderRadius)
    }

    /// Per-corner radii (`rounded-br-none`, `rounded-t-2xl`, …), or nil when
    /// the node uses only the uniform `rounded-*`.
    ///
    /// These ride the props bag rather than NodeStyle: the packed binary node
    /// carries a single `border_radius` float with no room for four. PHP emits
    /// all four whenever ANY corner is authored — each already resolved
    /// against the uniform radius — so the presence of `radius_tl` alone is
    /// the switch, and no per-corner defaulting is needed here.
    ///
    /// SwiftUI's `UnevenRoundedRectangle` names its corners leading/trailing,
    /// which flip under RTL. The Tailwind spellings we accept are physical
    /// (`tl` = top-LEFT), so leading is mapped to left. That matches the rest
    /// of this renderer — FlexContainer places everything off `bounds.minX`
    /// and has no RTL handling either — and is why the parser rejects
    /// Tailwind's logical `rounded-s-*` / `rounded-ee-*` spellings outright
    /// rather than pretending to honour them.
    private var cornerRadii: RectangleCornerRadii? {
        guard props.has("radius_tl") else { return nil }

        return RectangleCornerRadii(
            topLeading: max(0, number("radius_tl")),
            bottomLeading: max(0, number("radius_bl")),
            bottomTrailing: max(0, number("radius_br")),
            topTrailing: max(0, number("radius_tr"))
        )
    }

    // MARK: - Border

    private var borderWidth: CGFloat {
        let width = CGFloat(style?.borderWidth ?? 0)
        return max(0, SharedValueStore.shared.bound("border-width", in: props, initial: width) ?? width)
    }

    /// Only built for a node with a border width (see `body`).
    @ViewBuilder
    private func borderOverlay(dark: Bool, radius: CGFloat) -> some View {
        let width = borderWidth
        let darkBorder = dark ? props.getColor("dark_border_color", default: 0) : 0
        let argb = SharedValueStore.shared.boundColor("border-color", in: props, initial: style?.borderColor ?? 0)
            ?? (darkBorder != 0 ? darkBorder : (style?.borderColor ?? 0))
        let color = colorFromARGB(argb)

        // Both shapes are Insettable, so the border keeps drawing INSIDE the
        // bounds via strokeBorder — plain `stroke` would straddle the edge and
        // shift every existing border by half its width. Dashed, dotted and
        // per-side borders draw inside the bounds the same way (see NodeBorder).
        if let border = NodeBorder(props: props, width: width, radius: radius, radii: cornerRadii) {
            NodeBorderShape(border: border)
                .fill(color)
                .allowsHitTesting(false)
        } else if let radii = cornerRadii {
            UnevenRoundedRectangle(cornerRadii: radii)
                .strokeBorder(color, lineWidth: width)
        } else {
            RoundedRectangle(cornerRadius: radius)
                .strokeBorder(color, lineWidth: width)
        }
    }

    // MARK: - Shadow

    private var shadowRadius: CGFloat {
        let elevation = CGFloat(style?.elevation ?? 0)
        return max(0, SharedValueStore.shared.bound("elevation", in: props, initial: elevation) ?? elevation)
    }

    private var shadowY: CGFloat { shadowRadius / 2 }

    private var shadowColor: Color {
        shadowRadius > 0 ? .black.opacity(0.25) : .clear
    }

    // MARK: - Glow

    /// Soft colored halo from `glow-*` utilities / `glowColor` EDGE props.
    /// Distinct from elevation — zero offset, stacked twice for density.
    private var glowColor: Color {
        // default:0 → transparent sentinel; glow is opt-in.
        let argb = props.getColor("glow_color", default: 0)
        return colorFromARGB(SharedValueStore.shared.boundColor("glow_color", in: props, initial: argb) ?? argb)
    }

    private var glowRadius: CGFloat {
        max(0, number("glow_radius"))
    }

    private var glowOpacity: Double {
        min(max(0, Double(number("glow_opacity"))), 1)
    }

    // MARK: - Blur

    /// Gaussian blur radius from `blur-*` / `blur-[Npx]` / `blur` EDGE prop.
    /// Distinct from glow (halo) and elevation shadow (depth cast).
    private var blurRadius: CGFloat {
        max(0, number("blur"))
    }

    // MARK: - Opacity

    /// The node's `dark:opacity-*` in the dark, its own opacity otherwise.
    /// Read by key rather than by value, so `dark:opacity-0` hides it.
    static func opacity(style: NodeStyle?, props: GenericProps, dark: Bool) -> Double {
        if dark, props.has("dark_opacity") { return Double(props.getFloat("dark_opacity")) }
        return Double(style?.opacity ?? 1)
    }
}

// MARK: - ARGB Color Conversion

/// Convert a 32-bit ARGB integer to a SwiftUI Color.
/// Transparent (0x00000000) maps to Color.clear.
func colorFromARGB(_ argb: Int) -> Color {
    let v = UInt32(bitPattern: Int32(truncatingIfNeeded: argb))
    let a = Double((v >> 24) & 0xFF) / 255.0
    guard a > 0 else { return .clear }
    let r = Double((v >> 16) & 0xFF) / 255.0
    let g = Double((v >> 8) & 0xFF) / 255.0
    let b = Double(v & 0xFF) / 255.0
    return Color(.sRGB, red: r, green: g, blue: b, opacity: a)
}

/// Stacks two zero-offset colored shadows for a soft `glow-*` halo.
/// Applied only when a glow color + positive radius are present; no-ops
/// otherwise so elevation `shadow-*` stays the sole cast when unused.
private struct GlowShadowModifier: ViewModifier {
    let color: Color
    let radius: CGFloat
    let opacity: Double
    /// For a glow that moves: going out must not change the view's
    /// structure, which would build the content again.
    let isBound: Bool

    @ViewBuilder
    func body(content: Content) -> some View {
        if isBound || (radius > 0 && opacity > 0) {
            // Two stacked zero-offset shadows: outer (full radius, softer)
            // and inner (half radius, denser). Both x:0,y:0 so the halo sits
            // centered on the view rather than casting like elevation.
            content
                .shadow(color: color.opacity(opacity * 0.55), radius: radius, x: 0, y: 0)
                .shadow(color: color.opacity(opacity), radius: max(radius * 0.5, 1), x: 0, y: 0)
        } else {
            content
        }
    }
}

/// Applies SwiftUI `.blur(radius:)` when `blur-*` set a positive radius.
/// Softens the node's own pixels (filled shapes become soft orbs); layout
/// bounds are unchanged — bloom paints outside the frame like CSS filter.
private struct BlurFilterModifier: ViewModifier {
    let radius: CGFloat
    /// As for `GlowShadowModifier`.
    let isBound: Bool

    @ViewBuilder
    func body(content: Content) -> some View {
        if isBound || radius > 0 {
            content.blur(radius: radius)
        } else {
            content
        }
    }
}

/// Rounds the background of a node whose content is not cut off. Any
/// other gets a square one, for the clip to round, or to run into
/// the safe area (see `backgroundFill`), as a shape would not.
private struct FillModifier: ViewModifier {
    let fill: AnyShapeStyle
    let radius: CGFloat
    let radii: RectangleCornerRadii?
    let roundsCorners: Bool

    @ViewBuilder
    func body(content: Content) -> some View {
        if roundsCorners {
            // A view of its own, as `background(_:in:)` hands its shape on to
            // what is in the node, where iOS 26 then rounds the background
            // of a square child as well. Android and CSS don't do that.
            content.background {
                if let radii {
                    UnevenRoundedRectangle(cornerRadii: radii).fill(fill)
                } else {
                    RoundedRectangle(cornerRadius: radius).fill(fill)
                }
            }
        } else {
            content.background(fill)
        }
    }
}

/// Only clips when corner radius > 0. A zero-radius clipShape clips to a sharp
/// rectangle which cuts off content that slightly overflows (e.g. Toggle switches).
private struct ClipRadiusModifier: ViewModifier {
    let radius: CGFloat
    /// Per-corner radii, when the node used `rounded-<side>-*`. Wins over
    /// `radius`, which PHP has already folded into each corner.
    let radii: RectangleCornerRadii?
    /// For a radius that moves: coming to 0 must not change the view's
    /// structure, which would build the content again.
    let alwaysClips: Bool

    @ViewBuilder
    func body(content: Content) -> some View {
        if let radii {
            content.clipShape(UnevenRoundedRectangle(cornerRadii: radii))
        } else if radius > 0 || alwaysClips {
            content.clipShape(RoundedRectangle(cornerRadius: radius))
        } else {
            content
        }
    }
}

/// Applies the Liquid Glass material to an element when the `glass`
/// Tailwind class is set. iOS 26+ uses real `.glassEffect(...)`; older
/// iOS falls back to `.background(.regularMaterial / .ultraThinMaterial)`
/// — same shape inference, no specular reflection but still translucent
/// + blurred + adaptive to the content behind it.
///
/// Flags (matches `TailwindParser::parseGlassClass`):
///
///   bit 0 (1) — enabled
///   bit 1 (2) — prominent (button-only — ignored at this layer)
///   bit 2 (4) — interactive (touch-highlight feedback on the glass)
///   bit 3 (8) — clear (`.glassEffect(.clear)` — no tint backdrop;
///                fallback `.ultraThinMaterial`)
///
/// `prominent` does nothing here: Apple's `.glassEffect()` has no
/// prominent variant. Prominent flips a button to `.buttonStyle(.glassProminent)`
/// inside `NativeUIButtonRenderer`. This modifier just owns the generic
/// glass-on-arbitrary-surfaces path.
private struct GlassModifier: ViewModifier {
    let flags: Int
    let cornerRadius: CGFloat
    /// Per-corner radii when `rounded-<side>-*` was used, so a glass surface
    /// takes the same asymmetric outline as its clip and border.
    let cornerRadii: RectangleCornerRadii?
    /// `glass/80` → 0.8: how opaque the glass itself is drawn. 1 (no
    /// suffix) keeps the `.glassEffect` on the content, exactly as before.
    var opacity: CGFloat = 1

    private var enabled: Bool      { (flags & 1) != 0 }
    private var interactive: Bool  { (flags & 4) != 0 }
    private var clear: Bool        { (flags & 8) != 0 }
    private var faded: Bool        { enabled && opacity < 1 }

    func body(content: Content) -> some View {
        if faded {
            // The glass can't be faded while it's the content's own effect
            // without fading the content too, so it's drawn on its own
            // layer behind the content instead. Being behind, it gets no
            // touches, so `interactive` has no highlight while faded.
            content.background { fadedGlass.opacity(max(0, opacity)).allowsHitTesting(false) }
        } else {
            glass(content)
        }
    }

    /// The glass on its own, for `faded`: the same material and shape the
    /// unfaded path puts on the content.
    @ViewBuilder
    private var fadedGlass: some View {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) {
            Rectangle().fill(.clear).glassEffect(clear ? .clear : .regular, in: glassShape)
        } else {
            glassShape.fill(clear ? AnyShapeStyle(.ultraThinMaterial) : AnyShapeStyle(.regularMaterial))
        }
        #else
        glassShape.fill(clear ? AnyShapeStyle(.ultraThinMaterial) : AnyShapeStyle(.regularMaterial))
        #endif
    }

    /// The `#if` keeps `.glassEffect` out of the compilation entirely on
    /// pre-Xcode-26 toolchains, whose SDK has no such symbol — see
    /// `LiquidGlassAvailability.swift`.
    ///
    /// It gates the whole of `glass(_:)` rather than sitting inside it so that the
    /// Xcode 26 arm keeps the original `if / else if / else` chain verbatim.
    /// A `#if` nested in the `else` arm re-nests what ViewBuilder emits —
    /// `_ConditionalContent<_ConditionalContent<A, B>, C>` becomes
    /// `_ConditionalContent<A, _ConditionalContent<B, C>>` — which changes
    /// the view type on builds this fix is supposed to leave alone.
    #if compiler(>=6.2)
    @ViewBuilder
    private func glass(_ content: Content) -> some View {
        if !enabled {
            content
        } else if #available(iOS 26.0, *) {
            if clear {
                content.glassEffect(.clear.interactive(interactive), in: glassShape)
            } else {
                content.glassEffect(.regular.interactive(interactive), in: glassShape)
            }
        } else {
            fallback(content)
        }
    }
    #else
    @ViewBuilder
    private func glass(_ content: Content) -> some View {
        if !enabled {
            content
        } else {
            fallback(content)
        }
    }
    #endif

    /// Older-iOS fallback can't simulate touch-highlight — drop the
    /// interactive flag silently. `.ultraThinMaterial` is the closest
    /// analogue for `.clear`; `.regularMaterial` for the default.
    @ViewBuilder
    private func fallback(_ content: Content) -> some View {
        content.background(
            clear ? AnyShapeStyle(.ultraThinMaterial) : AnyShapeStyle(.regularMaterial),
            in: glassShape
        )
    }

    /// Infer the glass shape from the element's borderRadius. The
    /// Tailwind parser maps `rounded-full` → 9999, `rounded-{xs..3xl}`
    /// → fixed pt values, no `rounded-*` → 0.
    private var glassShape: AnyShape {
        if let cornerRadii {
            return AnyShape(UnevenRoundedRectangle(cornerRadii: cornerRadii))
        } else if cornerRadius >= 9999 {
            return AnyShape(Capsule())
        } else if cornerRadius > 0 {
            return AnyShape(RoundedRectangle(cornerRadius: cornerRadius))
        } else {
            return AnyShape(Rectangle())
        }
    }
}

// MARK: - Color Extensions (used by plugin renderers)

extension Color {
    init(argb: Int) {
        let v = UInt32(bitPattern: Int32(truncatingIfNeeded: argb))
        let a = Double((v >> 24) & 0xFF) / 255.0
        let r = Double((v >> 16) & 0xFF) / 255.0
        let g = Double((v >> 8) & 0xFF) / 255.0
        let b = Double(v & 0xFF) / 255.0
        self.init(.sRGB, red: r, green: g, blue: b, opacity: a)
    }
}

extension UIColor {
    convenience init(argb: Int) {
        let v = UInt32(bitPattern: Int32(truncatingIfNeeded: argb))
        let a = CGFloat((v >> 24) & 0xFF) / 255.0
        let r = CGFloat((v >> 16) & 0xFF) / 255.0
        let g = CGFloat((v >> 8) & 0xFF) / 255.0
        let b = CGFloat(v & 0xFF) / 255.0
        self.init(red: r, green: g, blue: b, alpha: a)
    }
}

/// Wraps content in `GlassEffectContainer` on iOS 26+, no-op on older iOS.
///
/// Apple recommends grouping glass effects in a container so they can
/// coordinate animations and avoid independent re-render artifacts. Without
/// a container, every glass effect operates standalone — when surrounding
/// state changes (e.g. a PHP re-render after a tap), each glass surface
/// tears down and rebuilds independently, producing a visible flicker
/// behind the touched element.
///
/// Apply this once at the screen root in each root renderer (Stack, Tabs,
/// etc.) — the container's effects are scoped to the subtree it wraps, so
/// one container per screen is the right granularity.
///
/// The `#if` keeps `GlassEffectContainer` out of the compilation entirely on
/// pre-Xcode-26 toolchains, whose SDK has no such symbol — see
/// `LiquidGlassAvailability.swift`.
struct WithGlassContainer: ViewModifier {
    func body(content: Content) -> some View {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) {
            GlassEffectContainer { content }
        } else {
            content
        }
        #else
        content
        #endif
    }
}

extension View {
    /// Convenience for `.modifier(WithGlassContainer())`.
    func withGlassContainer() -> some View {
        modifier(WithGlassContainer())
    }
}
