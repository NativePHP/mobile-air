import SwiftUI
import Testing

@testable import NativePHP

/// The rows PHP writes in `Presence.php`, as in `NodePresenceTest.kt`.
struct NodePresenceTests {
    @Test func goesFromOneLookToTheOther() throws {
        let presence = try #require(NodePresence("opacity,translate-y;0,0,24;1,1,0"))

        #expect(presence.look(at: 0) == NodePresence.Look(opacity: 0, translateY: 24))
        #expect(presence.look(at: 0.25) == NodePresence.Look(opacity: 0.25, translateY: 18))
        #expect(presence.look(at: 1) == NodePresence.Look())
    }

    @Test func goesPastTheLooksInBetween() throws {
        let presence = try #require(NodePresence("scale,shift-x;0,0,1;0.5,1.2,0;1,1,0"))

        #expect(presence.look(at: 0.25) == NodePresence.Look(shiftX: 0.5, scale: 0.6))
        #expect(presence.look(at: 0.5).scale == 1.2)
        #expect(abs(presence.look(at: 0.75).scale - 1.1) < 1e-9)
    }

    /// As a spring does.
    @Test func carriesOnPastTheEnd() throws {
        let presence = try #require(NodePresence("scale;0,0.5;1,1"))
        #expect(presence.look(at: 1.2).scale == 1.1)
        #expect(presence.look(at: -0.2).scale == 0.4)
    }

    @Test func leavesOutAPartItDoesNotKnow() throws {
        let presence = try #require(NodePresence("sparkle,scale;0,3,0;1,1,1"))
        #expect(presence.look(at: 0) == NodePresence.Look(scale: 0))
    }

    @Test(arguments: ["", "fade", "scale;0,1", "scale;0,1;1", "scale;0,1;1,big"])
    func refusesWhatItCannotRead(wire: String) {
        #expect(NodePresence(wire) == nil)
    }
}
