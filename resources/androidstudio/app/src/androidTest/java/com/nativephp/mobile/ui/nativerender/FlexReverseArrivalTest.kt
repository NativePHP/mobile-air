package com.nativephp.mobile.ui.nativerender

import org.junit.Assert.assertSame
import org.junit.Test

/** Runs on a device, since [NodeArrival] reads the system's clock. */
class FlexReverseArrivalTest {
    @Test
    fun aReversedLineKeepsItsArrival() {
        val node = NativeUINode(1, "column", null, null, GenericProps(mapOf("flex_reverse" to true)), 0, 0, emptyList())
        node.arrival = NodeArrival(delay = 0)

        assertSame(node.arrival, node.resolved(390f).arrival)
    }
}
