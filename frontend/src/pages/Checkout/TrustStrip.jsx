import { QrCodeIcon, ShieldCheckIcon, ZapIcon } from 'lucide-react';
import km from '../../locales/km';

const ITEMS = [
  [QrCodeIcon, km.trust.khqr],
  [ShieldCheckIcon, km.trust.password],
  [ZapIcon, km.trust.instant],
];

export default function TrustStrip() {
  return (
    <ul className="grid grid-cols-3 gap-2 text-balance text-center text-xs text-muted-foreground sm:gap-4">
      {ITEMS.map(([Icon, label]) => (
        <li key={label} className="flex flex-col items-center gap-2">
          <span className="grid size-10 place-items-center rounded-full border border-success/25 bg-success/10 text-success">
            <Icon aria-hidden="true" className="size-5" />
          </span>
          {label}
        </li>
      ))}
    </ul>
  );
}
