import { Gamepad2Icon, ZapIcon } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import km from '../../locales/km';

export default function StorefrontHeader() {
  return (
    <header className="border-b border-white/10 bg-white/[0.03] md:backdrop-blur-md">
      <div className="mx-auto grid max-w-2xl grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-2 px-4 py-3 sm:gap-y-0">
        <span
          aria-hidden="true"
          className="relative grid size-11 place-items-center rounded-xl bg-gradient-to-br from-indigo-500 to-violet-700 text-white shadow-[0_0_24px_-4px_rgb(99_102_241/0.8)] sm:row-span-2"
        >
          <Gamepad2Icon className="size-6" />
          <ZapIcon className="absolute -right-1.5 -top-1.5 size-5 fill-warning text-background" />
        </span>
        <h1 className="text-xl font-bold">
          TopUp<span className="text-accent-foreground">KH</span>
        </h1>
        <Badge variant="success" className="gap-2 sm:row-span-2">
          <span aria-hidden="true" className="relative size-2 rounded-full bg-success">
            <span className="absolute inset-0 animate-ping rounded-full bg-success" />
          </span>
          {km.checkout.live}
        </Badge>
        <p className="col-span-full text-balance text-xs text-muted-foreground sm:col-span-1 sm:col-start-2">
          {km.checkout.tagline}
        </p>
      </div>
    </header>
  );
}
