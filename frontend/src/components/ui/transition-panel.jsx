import { useLayoutEffect, useRef } from "react"

import { animateWithSpring } from "@/lib/motion"

/**
 * From motion-primitives. The original keeps the old panel on the page until it has faded out, so for a moment there are
 * two, also for the focus and for screen readers. Here only the new panel moves. It comes from the right, or from the
 * left when `activeIndex` goes down.
 */
function TransitionPanel({ activeIndex, ...props }) {
  const panelRef = useRef(null)
  const shownIndexRef = useRef(activeIndex)

  useLayoutEffect(() => {
    const direction = Math.sign(activeIndex - shownIndexRef.current)

    shownIndexRef.current = activeIndex
    if (direction !== 0) {
      animateWithSpring(panelRef.current, {
        opacity: [0, 1],
        transform: [`translateX(${direction * 2}rem)`, "none"],
      })
    }
  }, [activeIndex])

  return <div ref={panelRef} {...props} />
}

export { TransitionPanel }
