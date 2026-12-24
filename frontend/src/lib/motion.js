import { spring } from "motion"
import { animate } from "motion/mini"

/** Matches when the customer has not turned animations off. A browser that cannot tell counts as turned off. */
export const MOTION_QUERY = "(prefers-reduced-motion: no-preference)"

const SPRING = { type: spring, visualDuration: 0.3, bounce: 0.2 }

/**
 * Moves an element with a spring, from the first to the last value of `keyframes`. The browser runs the animation itself
 * (Web Animations API), so it stays smooth while a slow phone is busy, and the element is never hidden without it.
 */
export function animateWithSpring(element, keyframes) {
  if (window.matchMedia?.(MOTION_QUERY).matches) {
    animate(element, keyframes, SPRING)
  }
}
