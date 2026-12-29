import Testing
@testable import NativePHP

struct HotReloadServerTests {

    /// `native:watch` works out the same ports in PHP.
    /// IosHotReloadTriggerTest.php checks these IDs there.
    @Test func appPortMatchesTheWatcher() {
        #expect(HotReloadServer.ownPort(for: "com.example.app") == 28075)
        #expect(HotReloadServer.ownPort(for: "com.example.other") == 27538)
    }
}
