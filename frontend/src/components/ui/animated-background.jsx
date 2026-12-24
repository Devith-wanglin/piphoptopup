import { createContext, useContext, useLayoutEffect, useRef } from "react"

import { animateWithSpring } from "@/lib/motion"
import { cn } from "@/lib/utils"

const LastItemContext = createContext(null)

/** Goes around the items that share one background. It remembers the item that had the background last. */
function AnimatedBackgroundGroup({ children }) {
  const lastItemRef = useRef(null)

  return <LastItemContext.Provider value={lastItemRef}>{children}</LastItemContext.Provider>
}

/**
 * From motion-primitives. Put it into the selected item only. It glides there from the item that had it before.
 * The original needs the layout animations of Motion (40 kB). This one measures the two items itself.
 */
function AnimatedBackground({ className }) {
  const backgroundRef = useRef(null)
  const lastItemRef = useContext(LastItemContext)

  useLayoutEffect(() => {
    const item = backgroundRef.current.parentElement
    const lastItem = lastItemRef.current

    // In development React runs effects twice. The second time there is nothing left to do.
    if (item === lastItem) {
      return
    }
    lastItemRef.current = item
    if (lastItem?.isConnected) {
      const from = lastItem.getBoundingClientRect()
      const to = item.getBoundingClientRect()

      animateWithSpring(backgroundRef.current, {
        transform: [`translate(${from.left - to.left}px, ${from.top - to.top}px)`, "none"],
      })
    } else {
      animateWithSpring(backgroundRef.current, { opacity: [0, 1], transform: ["scale(0.95)", "none"] })
    }
  }, [lastItemRef])

  return (
    <span
      ref={backgroundRef}
      aria-hidden="true"
      className={cn("pointer-events-none absolute inset-0 -z-10 rounded-[inherit]", className)}
    />
  )
}

export { AnimatedBackground, AnimatedBackgroundGroup }
