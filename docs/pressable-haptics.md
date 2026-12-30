# Pressable haptics

With a native haptic provider installed, a pressable can give tactile feedback
as soon as the platform accepts its tap, before PHP handles `@press`.

```blade
<native:pressable haptic="selection" @press="choose(42)">
    <native:text>Choose this plan</native:text>
</native:pressable>
```

In PHP use `Pressable::make(...)->haptic('selection')`. Omit `haptic` or use
`none` for silence. A tap that opens `:menu` skips the cue. With `:context-menu`,
the ordinary tap still requests it and the long press keeps its own feedback.
Do not repeat the cue in the PHP handler. Confirm a successful save separately,
once the save completes.

## Providing feedback from a plugin

Install one player at startup on the UI thread. Core forwards the name once
per activation, including VoiceOver and TalkBack. Without a player the tap
still works and plays nothing. The plugin chooses the names it supports,
ignores unknown names and honours app and system settings.

```swift
// iOS, on the main actor
PressableHaptics.player = { name in
    if name == "selection" { UISelectionFeedbackGenerator().selectionChanged() }
}
```

```kotlin
// Android: com.nativephp.mobile.ui.nativerender.PressableHaptics
PressableHaptics.player = { view, name ->
    if (name == "selection") view.performHapticFeedback(android.view.HapticFeedbackConstants.CONTEXT_CLICK)
}
```

Use the supplied Android view only during the call. The player runs inline
before dispatch, so keep it quick and do not dispatch another press.
