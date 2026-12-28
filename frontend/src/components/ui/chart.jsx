import * as React from "react"
import * as RechartsPrimitive from "recharts"

import { cn } from "@/lib/utils"

const ChartContext = React.createContext(null)

function useChart() {
  const context = React.useContext(ChartContext)

  if (!context) {
    throw new Error("useChart must be used within a <ChartContainer />")
  }

  return context
}

/**
 * `config` describes every series by its data key: { label, color, format }. `color` becomes the CSS variable
 * `--color-<key>`, and `format` turns a value of the tooltip into text.
 * The registry writes the colors into a <style> element for each theme. Our colors are CSS variables already.
 */
function ChartContainer({ className, children, config, style, ...props }) {
  const colors = Object.fromEntries(Object.entries(config).map(([key, { color }]) => [`--color-${key}`, color]))

  return (
    <ChartContext.Provider value={config}>
      <div
        className={cn(
          "flex justify-center text-xs [&_.recharts-cartesian-axis-tick_text]:fill-muted-foreground [&_.recharts-cartesian-grid_line]:stroke-border [&_.recharts-rectangle.recharts-tooltip-cursor]:fill-muted [&_.recharts-rectangle.recharts-tooltip-cursor]:stroke-none [&_.recharts-reference-line_line]:stroke-input [&_.recharts-surface]:outline-none",
          className
        )}
        style={{ ...colors, ...style }}
        {...props}
      >
        <RechartsPrimitive.ResponsiveContainer>{children}</RechartsPrimitive.ResponsiveContainer>
      </div>
    </ChartContext.Provider>
  )
}

const ChartTooltip = RechartsPrimitive.Tooltip

function ChartTooltipContent({ active, payload, label, formatLabel, className }) {
  const config = useChart()

  if (!active || !payload?.length) {
    return null
  }

  return (
    <div
      className={cn(
        "grid min-w-32 gap-1.5 rounded-lg border border-border bg-background px-2.5 py-1.5 text-xs text-foreground shadow-xl",
        className
      )}
    >
      <p className="font-medium">{formatLabel?.(label) ?? label}</p>
      {payload.map(({ dataKey, value }) => (
        <p key={dataKey} className="flex items-center gap-2">
          <ChartSwatch dataKey={dataKey} />
          <span className="text-muted-foreground">{config[dataKey].label}</span>
          <span className="ml-auto pl-2 font-medium tabular-nums">{config[dataKey].format?.(value) ?? value}</span>
        </p>
      ))}
    </div>
  )
}

const ChartLegend = RechartsPrimitive.Legend

function ChartLegendContent({ className }) {
  const config = useChart()

  return (
    <div className={cn("flex flex-wrap items-center justify-center gap-4 pt-3 text-muted-foreground", className)}>
      {Object.entries(config).map(([key, { label }]) => (
        <span key={key} className="flex items-center gap-1.5">
          <ChartSwatch dataKey={key} />
          {label}
        </span>
      ))}
    </div>
  )
}

function ChartSwatch({ dataKey }) {
  return (
    <span className="size-2.5 shrink-0 rounded-[2px]" style={{ backgroundColor: `var(--color-${dataKey})` }} />
  )
}

export { ChartContainer, ChartTooltip, ChartTooltipContent, ChartLegend, ChartLegendContent }
