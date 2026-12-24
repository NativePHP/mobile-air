package com.nativephp.mobile.ui.nativerender

import androidx.activity.compose.BackHandler
import androidx.compose.animation.core.AnimationSpec
import androidx.compose.animation.core.Easing
import androidx.compose.animation.core.FastOutLinearInEasing
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.InfiniteRepeatableSpec
import androidx.compose.animation.core.InfiniteTransition
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.LinearOutSlowInEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.animateOffsetAsState
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.text.selection.DisableSelection
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.GraphicsLayerScope
import androidx.compose.ui.graphics.TransformOrigin
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTag
import androidx.compose.ui.unit.dp

private val BOUND_TRANSFORMS = listOf(
    "translate-x_sv", "translate-y_sv",
    "scale_sv", "scale-x_sv", "scale-y_sv",
    "rotate_sv", "rotate-x_sv", "rotate-y_sv", "skew-x_sv", "skew-y_sv",
)

/** What a node scales and turns around: its centre, unless `transform-origin` says otherwise. */
private fun transformOriginOf(props: GenericProps): TransformOrigin =
    TransformOrigin(props.getFloat("origin-x", 0.5f), props.getFloat("origin-y", 0.5f))

/**
 * The transforms and opacity of a node that follows shared values. The layer
 * reads them as it's drawn, so a change reaches the screen without composing
 * or measuring anything.
 */
private class BoundTransform(props: GenericProps) {
    /** A prop's own number, or the value it follows. */
    private class Followed(props: GenericProps, prop: String, identity: Float) {
        private val ref = props.getString("${prop}_sv", "")
        private val literal = props.getFloat(prop, identity)
        val isBound get() = ref.isNotEmpty()

        fun value(initial: Float = literal): Float =
            if (ref.isEmpty()) literal else SharedValueStore.evaluate(ref, initial) ?: initial

        fun literalOr(other: Float): Float = if (literal.isNaN()) other else literal
    }

    private val translateX = Followed(props, "translate-x", 0f)
    private val translateY = Followed(props, "translate-y", 0f)
    private val scale = Followed(props, "scale", 1f)
    private val scaleX = Followed(props, "scale-x", 1f)
    private val scaleY = Followed(props, "scale-y", 1f)
    private val rotate = Followed(props, "rotate", 0f)
    private val rotateX = Followed(props, "rotate-x", 0f)
    private val rotateY = Followed(props, "rotate-y", 0f)
    private val skewX = Followed(props, "skew-x", 0f)
    private val skewY = Followed(props, "skew-y", 0f)
    private val opacity = Followed(props, "opacity", Float.NaN)
    private val perspective = props.getFloat("perspective", USUAL_PERSPECTIVE)
    val origin = transformOriginOf(props)

    /** Null for a node that never leans. */
    val skew: (() -> Offset)? =
        if (props.has("skew-x") || props.has("skew-y") || skewX.isBound || skewY.isBound) {
            { Offset(skewX.value(), skewY.value()) }
        } else {
            null
        }

    fun applyTo(layer: GraphicsLayerScope, literalOpacity: Float) = with(layer) {
        // dp to pixels, as for the animated layer in NodeView.
        translationX = translateX.value().dp.toPx()
        translationY = translateY.value().dp.toPx()
        val both = scale.value()
        this.scaleX = both * this@BoundTransform.scaleX.value()
        this.scaleY = both * this@BoundTransform.scaleY.value()
        rotationZ = rotate.value()
        rotationX = rotateX.value()
        rotationY = rotateY.value()
        transformOrigin = origin
        cameraDistance = cameraDistance(perspective, density)
        // An opacity that isn't bound is nodeStyle's.
        if (opacity.isBound) {
            val initial = opacity.literalOr(literalOpacity)
            alpha = opacity.value(initial).coerceIn(0f, 1f)
        }
    }
}

/**
 * Recursive composable that renders a NativeUINode and its children.
 * Dispatches to registered renderers via NativeRendererRegistry.
 * Falls back to a flex container for unknown types.
 *
 * @param overrideModifier Optional modifier from parent FlexContainer that includes
 *   flex-specific properties (weight, margin). When provided, it's prepended to
 *   the node's own layout/style/gesture modifiers.
 */
@Composable
fun NodeView(node: NativeUINode, overrideModifier: Modifier? = null) {
    // Resolve responsive (`md:` / `lg:`) variants against the live window
    // width — LocalAvailableWidth is the root BoxWithConstraints' maxWidth —
    // so no renderer has to know breakpoints exist. resolved() returns a
    // cached node per winning variant, so identity stays stable between
    // resizes and key(node.id, node.type) below keeps its state.
    ResolvedNodeView(node.resolved(LocalAvailableWidth.current), overrideModifier)
}

@Composable
private fun ResolvedNodeView(node: NativeUINode, overrideModifier: Modifier? = null) {
    key(node.id, node.type) {
        val renderer = NativeRendererRegistry.get(node.type)
        val isDarkMode = isSystemInDarkTheme()
        val safeAreaTop = LocalSafeAreaTop.current
        val safeAreaBottom = LocalSafeAreaBottom.current
        val safeAreaLeft = LocalSafeAreaLeft.current
        val safeAreaRight = LocalSafeAreaRight.current
        val availableWidth = LocalAvailableWidth.current
        val availableHeight = LocalAvailableHeight.current

        // Start with flex modifier from parent (weight, margin), then add own modifiers.
        // Order: margin/weight → style (background/border) → layout (padding) → gestures
        // Background must come BEFORE padding so it covers the padded area (CSS box model).
        val base = (overrideModifier ?: run {
            // No parent FlexContainer — apply size from node layout directly
            var mod: Modifier = Modifier
            val layout = node.layout
            if (layout != null) {
                // Constraint bounds first, so a `w-full max-w-*` node fills
                // within its bound rather than being clamped afterwards —
                // same ordering rule as `buildChildModifier`.
                mod = mod.applySizeConstraints(layout)
                if (!node.props.has("width_sv")) when (layout.widthMode) {
                    SizeMode.FILL -> mod = mod.fillMaxWidth()
                    SizeMode.FIXED -> if (layout.width > 0f) mod = mod.width(layout.width.dp)
                    SizeMode.PERCENT -> if (layout.width > 0f) {
                        mod = mod.fillMaxWidth((layout.width / 100f).coerceIn(0f, 1f))
                    }
                }
                if (!node.props.has("height_sv")) when (layout.heightMode) {
                    SizeMode.FILL -> mod = mod.fillMaxHeight()
                    SizeMode.FIXED -> if (layout.height > 0f) mod = mod.height(layout.height.dp)
                    SizeMode.PERCENT -> if (layout.height > 0f) {
                        mod = mod.fillMaxHeight((layout.height / 100f).coerceIn(0f, 1f))
                    }
                }
            }
            mod
        }).boundSize(node).nodeMeasure(
            node.props,
            overflows = LocalInBoundHeight.current && (node.layout?.heightMode ?: SizeMode.WRAP) == SizeMode.WRAP,
        ).let { own ->
            if (Side.bindsMargin(node.props)) Modifier.boundMargin(node).then(own) else own
        }
        // Order matters: gestures must come BEFORE padding so the
        // clickable bounds cover the FULL sized surface (background +
        // padding region), not just the inner content rect. Compose
        // applies modifiers outer→inner; if `nodeLayout` (padding) ran
        // before `nodeGestures` the ripple would be inset by the
        // padding and visibly fall short of the pressable's edges —
        // looks like the ripple is "ignoring" the padding.
        //
        // Stack: size (base) → bg/border (nodeStyle) → optional clip
        // (rounded tappable surfaces) → click region (nodeGestures) →
        // inset children (nodeLayout).
        //
        // The conditional `.clip(nodeShape(...))` is the reason
        // ripples stay inside the pill / rounded-button shape instead
        // of bleeding past the corners. It applies ONLY when both
        // conditions hold:
        //   - the node has a press / long-press handler (so ripple
        //     will actually be drawn — clipping a non-tappable surface
        //     wouldn't do anything useful)
        //   - the node has a non-zero uniform radius, OR per-corner
        //     radii from `rounded-<side>-*` (which can be asymmetric
        //     with a zero uniform radius — a squared-off chat bubble)
        // Non-tappable rounded surfaces (cards, chips with overflowing
        // avatars, etc.) intentionally skip the clip — the existing
        // policy in NodeModifiers.kt explains why we don't clip
        // unconditionally: it'd cut off children that legitimately
        // overflow the rounded shape.
        val hasPress = node.onPress != 0 || node.onLongPress != 0
        val radius = node.style?.borderRadius ?: 0f

        // ── Phase 1a/1b — animation + transform value resolution ─────
        val animateDuration = node.props.getFloat("animate-duration", 0f)
        val animateLoop = node.props.getBool("animate-loop")

        // SharedValue bindings (companion `_sv` props) take precedence
        // over literals. Reading the value here subscribes this composable
        // to it. The literal (PHP's snapshot of the SharedValue at publish
        // time) doubles as the number for an id the store hasn't seen yet
        // — fresh from a re-render that minted a new SharedValue — so it
        // renders at its initial value instead of 0.
        //
        // A bound node without an animation of its own skips all that: its
        // layer reads the values (see `BoundTransform`), so one that moves
        // only draws the node again instead of composing it on every frame.
        val opacityBound = node.props.has("opacity_sv")
        val hasSharedBinding = opacityBound || BOUND_TRANSFORMS.any { node.props.has(it) }
        val boundTransform = if (hasSharedBinding && animateDuration <= 0f && !animateLoop) BoundTransform(node.props) else null

        fun transform(prop: String, identity: Float = 0f): Float {
            if (boundTransform != null) return identity
            val literal = node.props.getFloat(prop, identity)
            return SharedValueStore.bound(prop, node.props, literal) ?: literal
        }

        val translateX = transform("translate-x")
        val translateY = transform("translate-y")
        val scaleVal = transform("scale", 1f)
        val scaleXVal = scaleVal * transform("scale-x", 1f)
        val scaleYVal = scaleVal * transform("scale-y", 1f)
        val rotateVal = transform("rotate")
        val rotateXVal = transform("rotate-x")
        val rotateYVal = transform("rotate-y")
        val skews = boundTransform == null &&
            (node.props.has("skew-x") || node.props.has("skew-y") || node.props.has("skew-x_sv") || node.props.has("skew-y_sv"))
        val skewTarget = if (skews) Offset(transform("skew-x"), transform("skew-y")) else Offset.Zero

        val hasTransforms = translateX != 0f || translateY != 0f
            || scaleXVal != 1f || scaleYVal != 1f
            || rotateVal != 0f || rotateXVal != 0f || rotateYVal != 0f
        val needsAnimLayer = animateDuration > 0f || hasTransforms || animateLoop

        // Compute animated values upfront so we can build the modifier
        // chain in the correct order below (graphicsLayer must come
        // BEFORE nodeStyle so transforms + alpha wrap the bg, not just
        // the inner content — same reason `.contentShape` doesn't help
        // here: it's a draw-layer issue, not a hit-test one).
        var animAlpha = 1f
        var animTx = 0f
        var animTy = 0f
        var animScaleX = 1f
        var animScaleY = 1f
        var animRotate = 0f
        var animRotateX = 0f
        var animRotateY = 0f
        var applyAnimAlpha = false
        var animSkew = skewTarget

        val darkOpacity = if (isDarkMode) node.props.getFloat("dark_opacity", 0f) else 0f
        val literalOpacity = when {
            darkOpacity > 0f -> darkOpacity
            else -> node.style?.opacity ?: 1f
        }

        if (needsAnimLayer) {
            val targetOpacity = SharedValueStore.bound("opacity", node.props, node.props.getFloat("opacity", literalOpacity))
                ?: literalOpacity
            val easingName = node.props.getString("animate-easing", "ease-in-out")
            val isSpring = easingName == "spring"
            val easing: Easing = when (easingName) {
                "linear"      -> LinearEasing
                "ease-in"     -> FastOutLinearInEasing
                "ease-out"    -> LinearOutSlowInEasing
                "ease-in-out" -> FastOutSlowInEasing
                else          -> FastOutSlowInEasing
            }
            val effectiveMs = if (animateDuration > 0f) animateDuration.toInt() else 600

            // `animate-easing="spring"` uses Compose's spring physics
            // instead of a tween, to match SwiftUI's `.spring(...)`.
            // Duration on spring is approximate — the dampingRatio /
            // stiffness drive the actual feel.
            val delayMs = node.props.getFloat("animate-delay", 0f).toInt().coerceAtLeast(0)

            fun <T> oneShotSpec(): androidx.compose.animation.core.AnimationSpec<T> =
                if (isSpring) spring(dampingRatio = Spring.DampingRatioMediumBouncy, stiffness = Spring.StiffnessMedium)
                else tween(durationMillis = animateDuration.toInt().coerceAtLeast(1), delayMillis = delayMs, easing = easing)

            if (animateLoop) {
                val infinite = rememberInfiniteTransition(label = "node_loop")
                // `infiniteRepeatable` only accepts duration-based specs,
                // so `spring` falls back to a tween for loop mode —
                // springs have natural completion, the "yoyo" repeat
                // wouldn't have a meaningful spring shape anyway.
                // `animate-delay` staggers loop phases across siblings via
                // a start offset rather than a per-cycle delay.
                val loopSpec = infiniteRepeatable<Float>(
                    animation = tween(durationMillis = effectiveMs, easing = easing),
                    repeatMode = RepeatMode.Reverse,
                    initialStartOffset = androidx.compose.animation.core.StartOffset(
                        delayMs, androidx.compose.animation.core.StartOffsetType.Delay
                    ),
                )
                animAlpha   = infinite.animateFloat(initialValue = 1f, targetValue = targetOpacity, animationSpec = loopSpec, label = "loop_alpha").value
                animTx      = infinite.animateFloat(initialValue = 0f, targetValue = translateX,    animationSpec = loopSpec, label = "loop_tx").value
                animTy      = infinite.animateFloat(initialValue = 0f, targetValue = translateY,    animationSpec = loopSpec, label = "loop_ty").value
                animScaleX  = infinite.animateFloat(initialValue = 1f, targetValue = scaleXVal,     animationSpec = loopSpec, label = "loop_scale_x").value
                animScaleY  = infinite.animateFloat(initialValue = 1f, targetValue = scaleYVal,     animationSpec = loopSpec, label = "loop_scale_y").value
                animRotate  = infinite.animateFloat(initialValue = 0f, targetValue = rotateVal,     animationSpec = loopSpec, label = "loop_rotate").value
                animRotateX = infinite.animateFloat(initialValue = 0f, targetValue = rotateXVal,    animationSpec = loopSpec, label = "loop_rotate_x").value
                animRotateY = infinite.animateFloat(initialValue = 0f, targetValue = rotateYVal,    animationSpec = loopSpec, label = "loop_rotate_y").value
                if (skews) animSkew = loopedSkew(infinite, skewTarget, loopSpec)
                applyAnimAlpha = true
            } else {
                val spec: androidx.compose.animation.core.AnimationSpec<Float> = oneShotSpec()
                animAlpha   = animateFloatAsState(targetValue = targetOpacity, animationSpec = spec, label = "node_alpha").value
                animTx      = animateFloatAsState(targetValue = translateX,    animationSpec = spec, label = "node_tx").value
                animTy      = animateFloatAsState(targetValue = translateY,    animationSpec = spec, label = "node_ty").value
                animScaleX  = animateFloatAsState(targetValue = scaleXVal,     animationSpec = spec, label = "node_scale_x").value
                animScaleY  = animateFloatAsState(targetValue = scaleYVal,     animationSpec = spec, label = "node_scale_y").value
                animRotate  = animateFloatAsState(targetValue = rotateVal,     animationSpec = spec, label = "node_rotate").value
                animRotateX = animateFloatAsState(targetValue = rotateXVal,    animationSpec = spec, label = "node_rotate_x").value
                animRotateY = animateFloatAsState(targetValue = rotateYVal,    animationSpec = spec, label = "node_rotate_y").value
                if (skews) animSkew = animatedSkew(skewTarget, oneShotSpec())
                applyAnimAlpha = animateDuration > 0f || opacityBound
            }
        }

        // ── Phase 2 — press feedback value resolution ────────────────
        val pressScale = node.props.getFloat("press-scale", 0f)
        val pressOpacityProp = node.props.getFloat("press-opacity", 0f)
        val pressTy = node.props.getFloat("press-translate-y", 0f)
        val hasPressFeedback = hasPress && (pressScale > 0f || pressOpacityProp > 0f || pressTy != 0f)
        // Remembered whether or not the node has feedback: a remember that
        // only runs on some renders moves every remembered value after it
        // when the node gains or loses feedback, and the next one read
        // crashed with a ClassCastException.
        val interactionSource = remember { MutableInteractionSource() }

        // ── Modifier chain ───────────────────────────────────────────
        // Outer to inner:
        //   base (sizing)
        //   → nodeExit / nodeEnter          (outside everything the node draws, but inside
        //                                    base: its `animate-layout` would follow a
        //                                    node that isn't in its place yet)
        //   → heroMorph                     (shared-element bounds; must wrap
        //                                    the background, not sit inside it)
        //   → pressFeedback                 (wraps everything for visual scale/alpha on press)
        //   → animation graphicsLayer       (wraps bg too so translate/alpha affect the box, not just inner content)
        //   → nodeStyle                     (background + border)
        //   → clip (rounded pressable)
        //   → nodeGestures                  (clickable; ripple now lives inside the scaled visual)
        //   → nodeAccessibility             (role, state, value and a11y-label; inside the clickable so its action survives)
        //   → nodeLayout                    (padding)
        var modifier: Modifier = base.nodeExit(node).nodeEnter(node)

        // Hidden from TalkBack: `a11y-hidden`, or outside an `a11y-modal`
        // overlay that is on screen. Outermost, so the clear also drops this
        // node's own click action and role, not only its children's.
        // The `ref` and the hidden mark go outside it, or the clear would
        // drop them too. The mark tells `Accessibility::focus()` the node is
        // hidden, unlike a decorative icon, which clears itself as well. It is
        // a key of our own rather than `hideFromAccessibility()`, which would
        // also hide the `ref` from UiAutomator and Maestro.
        val ref = node.props.getString("ref", "")
        if (node.id in LocalA11yHiddenByModal.current || NodeAccessibility.isHidden(node.type, node.props)) {
            modifier = modifier
                .semantics {
                    if (ref.isNotEmpty()) testTag = ref
                    this[A11yHidden] = Unit
                }
                .clearAndSetSemantics { }
        }

        // Shared-element morph goes FIRST, i.e. outermost.
        //
        // Compose modifiers wrap outer→inner, so anything applied before
        // `sharedBounds` is measured and drawn OUTSIDE the animated bounds.
        // Applied last it moved only the node's children: on the three-hop
        // chain the number travelled while its coloured box stayed put.
        // Outermost, the background, border, clip, padding and content all
        // ride the animated bounds together.
        //
        // Note this is the OPPOSITE order from iOS, where the equivalent
        // modifier sits late in the chain — SwiftUI applies modifiers
        // outward, so "last" there means the same thing "first" means here.
        modifier = modifier.heroMorph(node)

        if (hasPressFeedback) {
            modifier = modifier.pressFeedback(interactionSource, pressScale, pressOpacityProp, pressTy)
        }

        if (boundTransform != null) {
            modifier = modifier.graphicsLayer { boundTransform.applyTo(this, literalOpacity) }
            boundTransform.skew?.let { modifier = modifier.nodeSkew(boundTransform.origin, it) }
        } else if (needsAnimLayer) {
            modifier = modifier.graphicsLayer {
                if (applyAnimAlpha) alpha = animAlpha
                // PHP-side values are logical/dp units (matching iOS
                // points). Compose's `translationX/Y` take raw pixels,
                // so convert here. Without this every Android-side
                // translation is `1/density`× too small.
                translationX = animTx.dp.toPx()
                translationY = animTy.dp.toPx()
                scaleX = animScaleX
                scaleY = animScaleY
                rotationZ = animRotate
                rotationX = animRotateX
                rotationY = animRotateY
                transformOrigin = transformOriginOf(node.props)
                cameraDistance = cameraDistance(node.props.getFloat("perspective", USUAL_PERSPECTIVE), density)
            }
        }
        if (skews) modifier = modifier.nodeSkew(transformOriginOf(node.props)) { animSkew }

        modifier = modifier.nodeStyle(node.style, node.props, isDarkMode)

        // Per-corner radii also count as "has a radius" here — otherwise a
        // tappable bubble squared off with `rounded-br-none` would fall to the
        // un-clipped branch and its ripple would bleed past the rounded corners.
        if (hasPress && (radius > 0f || bindsCorners(node.props) || node.props.has("radius_tl"))) {
            modifier = modifier.nodeClip(radius, node.props)
        }
        // Its content is cut off at a bound size, so a box that closes takes
        // what is in it along, as on iOS.
        if (node.props.has("width_sv") || node.props.has("height_sv")) {
            modifier = modifier.clipToBounds()
        }
        // `overflow-hidden`: what hangs over the node's edges isn't drawn, nor
        // tapped. Inside nodeStyle, so its shadow still shows.
        if (node.layout?.overflow == Overflow.HIDDEN) {
            modifier = modifier.nodeClip(radius, node.props)
        }
        modifier = modifier.nodeGestures(node, interactionSource.takeIf { hasPressFeedback })

        // `ref` is both the test-targeting handle (Maestro / Compose UI tests)
        // AND the shared-element identity: two screens naming an element the
        // same thing morph it between them under a `morph` transition.
        if (ref.isNotEmpty()) {
            // testTag ONLY — deliberately not contentDescription. Overwriting
            // the description with an internal handle makes TalkBack announce
            // "photo-1" in place of whatever the element actually is, which
            // trades a real accessibility affordance for a test convenience.
            // The tag reaches UiAutomator (and therefore Maestro `id:`) via
            // `testTagsAsResourceId` set once at the root in NativeUIContent.
            //
            // Outside `nodeAccessibility`: an `a11y-label` there clears every
            // semantics modifier inside it, which would drop the tag.
            modifier = modifier.semantics { testTag = ref }
        }

        modifier = modifier
            .nodeAccessibility(node)
            .nodeLayout(
                node.layout, safeAreaTop, safeAreaBottom, availableWidth, availableHeight, safeAreaLeft, safeAreaRight,
                boundProps = node.props.takeIf { Side.bindsPadding(it) },
            )

        // Last, so children on their way out are drawn on the node's own
        // background.
        val exitHost = rememberExitHost(node)
        if (exitHost != null) {
            modifier = modifier.then(exitHost.modifier())
        }

        // In-place text change animation (`content_transition` — numeric
        // roll / crossfade). Wraps the content in AnimatedContent keyed on
        // the text prop; absent prop → straight render, hot path unchanged.
        val contentTransition = node.props.getString("content_transition", "")

        // A modal overlay with @a11yDismiss closes on system back, the
        // gesture Android users (and TalkBack's back action) use to leave a
        // dialog. Registered after the stack's own handler, so it wins
        // while the overlay is shown.
        val dismissId = node.props.getCallbackId("on_a11y_dismiss")
        if (dismissId != 0 && node.type in NodeAccessibility.CONTAINER_TYPES && node.props.getBool("a11y_modal")) {
            BackHandler { NativeElementBridge.sendPressEvent(dismissId, node.id) }
        }

        val renderContent: @Composable () -> Unit = {
            if (contentTransition.isNotEmpty()) {
                NodeContentTransition(node, contentTransition, modifier)
            } else if (renderer != null) {
                renderer.Render(node, modifier)
            } else {
                DefaultContainerNode(node, modifier)
            }
        }

        val hostedContent: @Composable () -> Unit = {
            // Whether or not there is a host: one that comes later would
            // otherwise move the content, and drop the state it has.
            CompositionLocalProvider(
                LocalExitHost provides exitHost,
                LocalInBoundHeight provides (LocalInBoundHeight.current || node.props.has("height_sv")),
            ) { renderContent() }
        }

        // Opt-in text selection (`select-text` / `select-none`). SelectionContainer
        // makes the whole wrapped subtree one selectable scope (drag handles +
        // Copy toolbar); DisableSelection carves a subtree back out inside a
        // selectable ancestor. Absent prop → rendered as-is (inherits ancestor).
        when (if (node.props.has("selectable")) node.props.getInt("selectable") else -1) {
            1 -> SelectionContainer { hostedContent() }
            0 -> DisableSelection { hostedContent() }
            else -> hostedContent()
        }
    }
}

// Of their own, as only a node that leans has them.
@Composable
private fun loopedSkew(loop: InfiniteTransition, target: Offset, spec: InfiniteRepeatableSpec<Float>): Offset = Offset(
    loop.animateFloat(initialValue = 0f, targetValue = target.x, animationSpec = spec, label = "loop_skew_x").value,
    loop.animateFloat(initialValue = 0f, targetValue = target.y, animationSpec = spec, label = "loop_skew_y").value,
)

@Composable
private fun animatedSkew(target: Offset, spec: AnimationSpec<Offset>): Offset =
    animateOffsetAsState(targetValue = target, animationSpec = spec, label = "node_skew").value

/**
 * Default container renderer — renders children using Compose Column/Row.
 * Used as fallback for unknown types and by container renderers.
 */
@Composable
fun DefaultContainerNode(node: NativeUINode, modifier: Modifier = Modifier) {
    if (node.children.isEmpty()) {
        Box(modifier = modifier)
    } else {
        val direction = when (node.type) {
            "row" -> FlexDirection.ROW
            else -> node.layout?.flexDirection ?: FlexDirection.COLUMN
        }

        val container: @Composable () -> Unit = {
            FlexContainer(
                direction = direction,
                justify = node.layout?.justifyContent ?: JustifyContent.START,
                align = node.layout?.alignItems ?: AlignItems.STRETCH,
                gap = node.gap,
                wrap = node.layout?.flexWrap ?: 0,
                childNodes = node.children,
                modifier = modifier
            ) {
                // Content is rendered by FlexContainer itself via NodeView calls
            }
        }

        // `animate-layout`: children slide to their new places and new ones
        // fade in (see `layoutMotion` in ComposeFlexLayout.kt).
        if (node.props.getBool("animate_layout")) {
            CompositionLocalProvider(
                LocalAnimateLayoutChildren provides true,
                LocalLayoutTiming provides node.props,
            ) { container() }
        } else {
            container()
        }
    }
}
