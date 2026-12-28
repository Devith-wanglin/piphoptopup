import * as React from "react"
import * as SheetPrimitive from "@radix-ui/react-dialog"
import { XIcon } from "lucide-react"

import { cn } from "@/lib/utils"
import km from "@/locales/km"

const Sheet = SheetPrimitive.Root

const SheetTrigger = SheetPrimitive.Trigger

/** Comes from the left. The other sides of the registry are left out, because no page uses them. */
const SheetContent = React.forwardRef(({ className, children, ...props }, ref) => (
  <SheetPrimitive.Portal>
    <SheetPrimitive.Overlay className="fixed inset-0 z-50 bg-black/60" />
    <SheetPrimitive.Content
      ref={ref}
      className={cn(
        "fixed inset-y-0 left-0 z-50 flex h-full w-3/4 max-w-xs flex-col border-r border-border bg-card text-card-foreground shadow-lg focus:outline-none motion-safe:animate-slide-in",
        className
      )}
      {...props}
    >
      {/* First, because Radix puts the focus on the first control that is not a link. */}
      <SheetPrimitive.Close className="absolute right-2 top-2 grid size-11 place-items-center rounded-md text-muted-foreground hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
        <XIcon aria-hidden="true" className="size-5" />
        <span className="sr-only">{km.common.close}</span>
      </SheetPrimitive.Close>
      {children}
    </SheetPrimitive.Content>
  </SheetPrimitive.Portal>
))
SheetContent.displayName = SheetPrimitive.Content.displayName

const SheetTitle = React.forwardRef(({ className, ...props }, ref) => (
  <SheetPrimitive.Title ref={ref} className={cn("text-lg font-bold", className)} {...props} />
))
SheetTitle.displayName = SheetPrimitive.Title.displayName

export { Sheet, SheetTrigger, SheetContent, SheetTitle }
