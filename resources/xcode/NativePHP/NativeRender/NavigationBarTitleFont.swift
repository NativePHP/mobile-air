import ObjectiveC
import SwiftUI
import UIKit

/// Gives the titles the system draws a bar's own font (`font_name` on a
/// stack, `nav_font_name` on tabs).
///
/// SwiftUI has no font API for `.navigationTitle`, so large and automatic
/// titles, and the small title they collapse to, take their font from UIKit.
/// It goes on the level's own `UINavigationItem`. The levels of a
/// `NavigationStack` share one `UINavigationBar`, and once any level has set a
/// background color, UIKit ignores title attributes set on that bar.
///
/// A level without a font is left alone, so it keeps the app's default.
struct NavigationBarTitleFontModifier: ViewModifier {
    /// PostScript name from `NativeChromeFontResolver`, or nil for the default.
    let fontName: String?

    func body(content: Content) -> some View {
        content.background {
            TitleFontProbe(fontName: fontName)
                .frame(width: 0, height: 0)
                .accessibilityHidden(true)
        }
    }
}

/// Finds the level it sits in and hands the font to that level's title.
private struct TitleFontProbe: UIViewControllerRepresentable {
    let fontName: String?

    func makeUIViewController(context: Context) -> Controller { Controller() }

    func updateUIViewController(_ controller: Controller, context: Context) {
        guard controller.fontName != fontName else { return }
        controller.fontName = fontName
        controller.apply()
    }

    final class Controller: UIViewController {
        var fontName: String?

        override func viewDidLoad() {
            super.viewDidLoad()
            view.isUserInteractionEnabled = false
        }

        // Not in a navigation controller yet on the first update.
        override func viewWillAppear(_ animated: Bool) {
            super.viewWillAppear(animated)
            apply()
        }

        override func viewIsAppearing(_ animated: Bool) {
            super.viewIsAppearing(animated)
            guard let (level, bar) = level() else { return }
            LevelTitleFont.of(level.navigationItem)?.keepLargeTitleOpen(in: level, bar: bar)
        }

        func apply() {
            guard let (level, bar) = level() else { return }
            let item = level.navigationItem
            if let titleFont = LevelTitleFont.of(item) {
                titleFont.fontName = fontName
            } else if let fontName {
                LevelTitleFont.attach(to: item, in: bar, fontName: fontName)
            }
        }

        /// The controller of the level this sits in, and the bar above it.
        private func level() -> (UIViewController, UINavigationBar)? {
            var level: UIViewController = self
            while let parent = level.parent {
                if let navigationController = parent as? UINavigationController {
                    return (level, navigationController.navigationBar)
                }
                level = parent
            }
            return nil
        }
    }
}

/// The title font of one level. Lives on the level's `UINavigationItem`, not in
/// the probe: SwiftUI makes a new probe when it rebuilds the level's content,
/// and that one must not take the styled appearances for the originals.
private final class LevelTitleFont {
    private typealias Slot = ReferenceWritableKeyPath<UINavigationItem, UINavigationBarAppearance?>

    /// The compact slots fall back to the first two when they're empty.
    private static let slots: [Slot] = [
        \.standardAppearance, \.scrollEdgeAppearance,
        \.compactAppearance, \.compactScrollEdgeAppearance,
    ]
    private static var key: UInt8 = 0

    var fontName: String? {
        didSet {
            guard fontName != oldValue else { return }
            if let fontName { fontNames.insert(fontName) }
            styleAll()
        }
    }

    /// Every font this level has had.
    private var fontNames: Set<String>
    private weak var item: UINavigationItem?
    private weak var bar: UINavigationBar?
    /// What each slot would hold without the font.
    private var originals: [Slot: UINavigationBarAppearance?] = [:]
    private var observations: [NSKeyValueObservation] = []
    private var isStyling = false
    private var hasAppeared = false

    static func of(_ item: UINavigationItem) -> LevelTitleFont? {
        objc_getAssociatedObject(item, &key) as? LevelTitleFont
    }

    static func attach(to item: UINavigationItem, in bar: UINavigationBar, fontName: String) {
        let titleFont = LevelTitleFont(item: item, bar: bar, fontName: fontName)
        objc_setAssociatedObject(item, &key, titleFont, .OBJC_ASSOCIATION_RETAIN_NONATOMIC)
    }

    private init(item: UINavigationItem, bar: UINavigationBar, fontName: String) {
        self.item = item
        self.bar = bar
        self.fontName = fontName
        fontNames = [fontName]
        for slot in Self.slots {
            originals[slot] = .some(item[keyPath: slot])
            // SwiftUI replaces the appearances when the level's background
            // color changes, which drops the font or brings back an earlier one.
            observations.append(item.observe(slot) { [weak self] item, _ in
                guard let self, !self.isStyling else { return }
                self.originals[slot] = .some(self.withoutFont(item[keyPath: slot], slot))
                self.style(slot)
            })
        }
        styleAll()
    }

    /// UIKit lays a pushed level out for a large title of the default height.
    /// When this font's is taller, a level at its top looks scrolled by the
    /// difference, and UIKit collapses the title. Pulling the content down for
    /// one layout keeps the title open; then it goes back to the top.
    func keepLargeTitleOpen(in level: UIViewController, bar: UINavigationBar) {
        guard !hasAppeared else { return }
        hasAppeared = true
        guard let fontName, let title = UIFont(name: fontName, size: 34),
              level.navigationItem.largeTitleDisplayMode != .never,
              level.navigationController?.viewControllers.first !== level,
              let scrollView = Self.scrollView(in: level.view),
              scrollView.adjustedContentInset.top > 0,
              abs(scrollView.contentOffset.y + scrollView.adjustedContentInset.top) < 1
        else { return }
        let standard = (originals[\.standardAppearance] ?? nil) ?? bar.standardAppearance
        let usual = standard.largeTitleTextAttributes[.font] as? UIFont
            ?? .systemFont(ofSize: 34, weight: .bold)
        guard title.lineHeight > usual.lineHeight else { return }

        // More than the difference, since a subtitle adds to the height.
        scrollView.contentOffset.y -= title.lineHeight
        DispatchQueue.main.async { [weak scrollView] in
            guard let scrollView, !scrollView.isTracking else { return }
            scrollView.contentOffset.y = -scrollView.adjustedContentInset.top
        }
    }

    private static func scrollView(in view: UIView) -> UIScrollView? {
        if let scrollView = view as? UIScrollView { return scrollView }
        for subview in view.subviews {
            if let scrollView = scrollView(in: subview) { return scrollView }
        }
        return nil
    }

    private func styleAll() {
        for slot in Self.slots { style(slot) }
    }

    private func style(_ slot: Slot) {
        guard let item, let bar else { return }
        isStyling = true
        defer { isStyling = false }
        let original = originals[slot] ?? nil
        guard let fontName,
              let title = UIFont(name: fontName, size: 17),
              let largeTitle = UIFont(name: fontName, size: 34),
              let styled = (original ?? Self.fallback(for: slot, in: bar))?.copy()
        else {
            item[keyPath: slot] = original
            return
        }
        styled.titleTextAttributes[.font] = title
        styled.largeTitleTextAttributes[.font] = largeTitle
        item[keyPath: slot] = styled
    }

    /// SwiftUI can build a replacement from an appearance styled here. Puts
    /// back the fonts from before.
    private func withoutFont(_ appearance: UINavigationBarAppearance?, _ slot: Slot) -> UINavigationBarAppearance? {
        guard let clean = appearance?.copy() else { return nil }
        let original = originals[slot] ?? nil
        if isOurs(clean.titleTextAttributes[.font]) {
            clean.titleTextAttributes[.font] = original?.titleTextAttributes[.font]
        }
        if isOurs(clean.largeTitleTextAttributes[.font]) {
            clean.largeTitleTextAttributes[.font] = original?.largeTitleTextAttributes[.font]
        }
        return clean
    }

    private func isOurs(_ font: Any?) -> Bool {
        (font as? UIFont).map { fontNames.contains($0.fontName) } ?? false
    }

    /// What UIKit uses for a slot the level leaves empty, so that filling it
    /// changes the font and nothing else.
    private static func fallback(for slot: Slot, in bar: UINavigationBar) -> UINavigationBarAppearance? {
        switch slot {
        case \.standardAppearance:
            return bar.standardAppearance
        case \.scrollEdgeAppearance:
            if let appearance = bar.scrollEdgeAppearance { return appearance }
            let appearance = bar.standardAppearance.copy()
            appearance.configureWithTransparentBackground()
            return appearance
        default:
            return nil
        }
    }
}
