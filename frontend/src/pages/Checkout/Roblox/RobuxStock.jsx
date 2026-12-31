import { ExternalLinkIcon } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import km from '../../../locales/km';

/** Without a group address there is no link. */
export default function RobuxStock({ isInStock, isInstant, groupUrl }) {
  if (isInStock) {
    return (
      <Badge variant="success" className="gap-2 px-3 py-1">
        <span aria-hidden="true" className="size-2 shrink-0 rounded-full bg-emerald-400" />
        {isInstant ? km.robux.inStock : km.liveStock.in_stock}
      </Badge>
    );
  }

  return (
    <div className="flex gap-3 rounded-2xl border border-white/10 bg-black/40 p-4">
      <span
        aria-hidden="true"
        className="mt-2.5 size-2.5 shrink-0 rounded-full bg-destructive shadow-[0_0_12px_2px_rgb(248_113_113/0.6)]"
      />
      <div className="min-w-0">
        <p className="font-semibold">{km.robux.outOfStock}</p>
        {groupUrl && (
          <a
            href={groupUrl}
            target="_blank"
            rel="noreferrer"
            className="rounded-sm text-sm font-medium text-accent-foreground underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          >
            {km.robux.joinGroup}
            <ExternalLinkIcon aria-hidden="true" className="mb-0.5 ml-1.5 inline size-3.5" />
          </a>
        )}
      </div>
    </div>
  );
}
