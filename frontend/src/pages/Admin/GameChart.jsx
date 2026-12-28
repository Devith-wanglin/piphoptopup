import { Bar, BarChart, CartesianGrid, ReferenceLine, XAxis, YAxis } from 'recharts';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent } from '@/components/ui/chart';
import kmAdmin from '../../locales/kmAdmin';
import { formatUsd } from '../../utils/format';
import { getGameName } from '../../utils/games';

const CONFIG = {
  revenue: { label: kmAdmin.common.revenue, color: 'hsl(var(--chart-1))', format: formatUsd },
  profit: { label: kmAdmin.common.profit, color: 'hsl(var(--chart-2))', format: formatUsd },
};

/** "-$300.00" becomes "-$300". */
const formatTick = (value) => formatUsd(value).replace(/\.00$/, '');

/**
 * Revenue and profit of each game. Hidden from screen readers, because the table below it has the same numbers.
 * `games` are the entries of `by_game` in the daily report.
 */
export default function GameChart({ games }) {
  const data = games.map(([slug, totals]) => ({
    name: getGameName(slug),
    revenue: Number(totals.revenue_usd),
    profit: Number(totals.profit_usd),
  }));

  return (
    <div aria-hidden="true" className="rounded-2xl bg-card p-4 shadow-sm ring-1 ring-border">
      <ChartContainer config={CONFIG} className="h-64">
        <BarChart data={data} barGap={2} accessibilityLayer={false}>
          <CartesianGrid vertical={false} />
          <XAxis dataKey="name" tickLine={false} axisLine={false} />
          <YAxis tickFormatter={formatTick} tickLine={false} axisLine={false} width="auto" />
          <ReferenceLine y={0} />
          <ChartTooltip content={<ChartTooltipContent />} />
          <ChartLegend content={<ChartLegendContent />} />
          {Object.keys(CONFIG).map((key) => (
            <Bar key={key} dataKey={key} fill={`var(--color-${key})`} maxBarSize={24} radius={[4, 4, 0, 0]} isAnimationActive={false} />
          ))}
        </BarChart>
      </ChartContainer>
    </div>
  );
}
