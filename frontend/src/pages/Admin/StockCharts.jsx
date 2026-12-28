import { Bar, BarChart, CartesianGrid, Line, LineChart, ReferenceLine, XAxis, YAxis } from 'recharts';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent } from '@/components/ui/chart';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import { formatRobux } from '../../utils/stock';

const POOL = { quantity: { label: kmAdmin.stock.quantity, color: 'hsl(var(--chart-2))', format: formatRobux } };

// A supplier has the same color in every chart.
const bySupplier = (format) => ({
  topix: { label: 'Topix', color: 'hsl(var(--chart-1))', format },
  limblox: { label: 'LimbLox', color: 'hsl(var(--chart-2))', format },
});
const LATENCY = bySupplier((value) => `${value} ms`);
const FAILED = bySupplier((value) => value);

const DAY_MS = 24 * 60 * 60 * 1000;

const AXIS = { tickLine: false, axisLine: false };

const formatTime = (at) => formatKhTime(new Date(at).toISOString());

function Panel({ title, children }) {
  return (
    <div className="min-w-0 rounded-2xl bg-card p-4 shadow-sm ring-1 ring-border">
      <p className="pb-3 text-sm font-semibold">{title}</p>
      {children}
    </div>
  );
}

/**
 * Hidden from screen readers, because TrendTables has the same numbers.
 */
export default function StockCharts({ trends }) {
  const pool = trends.pool.map(({ at, quantity }) => ({ at: Date.parse(at), quantity }));
  const pick = (name) =>
    trends.checks.map(({ at, topix, limblox }) => ({ at: Date.parse(at), topix: topix[name], limblox: limblox[name] }));
  const failed = pick('failed');
  const hasFailed = failed.some(({ topix, limblox }) => topix + limblox > 0);
  // More than a day needs the date, and less only the time.
  const isLong = failed.at(-1).at - failed[0].at > 2 * DAY_MS;
  const formatTick = (at) => (isLong ? formatTime(at).slice(5, 10) : formatTime(at).slice(11));
  // A little room after the last point, so that its tick and the line do not touch the edge.
  const end = Math.max(failed.at(-1).at, pool.at(-1)?.at ?? 0);
  const domain = [failed[0].at, end + Math.max(30 * 60 * 1000, Math.round((end - failed[0].at) * 0.04))];
  const time = { ...AXIS, dataKey: 'at', type: 'number', scale: 'time', domain, tickFormatter: formatTick, minTickGap: 32 };
  const tooltip = <ChartTooltip content={<ChartTooltipContent formatLabel={formatTime} />} />;

  return (
    <div aria-hidden="true" className="grid gap-4 xl:grid-cols-2">
      {pool.length > 0 && (
        <div className="min-w-0 xl:col-span-2">
          <Panel title={kmAdmin.stock.poolChart}>
            <ChartContainer config={POOL} className="h-64">
              <LineChart data={pool} accessibilityLayer={false}>
                <CartesianGrid vertical={false} />
                <XAxis {...time} />
                <YAxis {...AXIS} width="auto" domain={[0, (max) => Math.max(max, trends.low_stock)]} tickFormatter={(value) => value.toLocaleString('en-US')} />
                <ReferenceLine
                  y={trends.low_stock}
                  strokeDasharray="6 4"
                  strokeWidth={1.5}
                  label={{ value: kmAdmin.stock.lowLine(formatRobux(trends.low_stock)), position: 'insideTopLeft', className: 'fill-muted-foreground' }}
                />
                {tooltip}
                {/* Every number is valid until the next one. A gap is a check that failed. */}
                <Line
                  dataKey="quantity"
                  type="stepAfter"
                  stroke="var(--color-quantity)"
                  strokeWidth={2}
                  dot={pool.length < 2 ? { r: 4, fill: 'var(--color-quantity)', stroke: 'none' } : false}
                  isAnimationActive={false}
                />
              </LineChart>
            </ChartContainer>
          </Panel>
        </div>
      )}
      <Panel title={kmAdmin.stock.latencyChart}>
        <ChartContainer config={LATENCY} className="h-56">
          <LineChart data={pick('latency_ms')} accessibilityLayer={false}>
            <CartesianGrid vertical={false} />
            <XAxis {...time} />
            <YAxis {...AXIS} width="auto" tickFormatter={(value) => `${value.toLocaleString('en-US')} ms`} />
            {tooltip}
            <ChartLegend content={<ChartLegendContent />} />
            {Object.keys(LATENCY).map((code) => (
              <Line key={code} dataKey={code} stroke={`var(--color-${code})`} strokeWidth={2} dot={{ r: 2.5, fill: `var(--color-${code})` }} isAnimationActive={false} />
            ))}
          </LineChart>
        </ChartContainer>
      </Panel>
      <Panel title={kmAdmin.stock.failedChart}>
        {hasFailed ? (
          <ChartContainer config={FAILED} className="h-56">
            <BarChart data={failed} barGap={2} accessibilityLayer={false}>
              <CartesianGrid vertical={false} />
              <XAxis {...AXIS} dataKey="at" tickFormatter={formatTick} minTickGap={32} />
              <YAxis {...AXIS} width="auto" allowDecimals={false} />
              {tooltip}
              <ChartLegend content={<ChartLegendContent />} />
              {Object.keys(FAILED).map((code) => (
                <Bar key={code} dataKey={code} fill={`var(--color-${code})`} maxBarSize={24} radius={[4, 4, 0, 0]} isAnimationActive={false} />
              ))}
            </BarChart>
          </ChartContainer>
        ) : (
          <p className="grid h-56 place-items-center text-sm text-muted-foreground">{kmAdmin.stock.noFailed}</p>
        )}
      </Panel>
    </div>
  );
}
