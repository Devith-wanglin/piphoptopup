import { Gamepad2Icon, ReceiptTextIcon, ZapIcon } from 'lucide-react';
import { NavLink } from 'react-router-dom';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import km from '../../locales/km';

/** With `isCompact` it is only one line on a phone, so that there is more room for the KHQR. */
export default function StorefrontHeader({ isCompact = false }) {
  const extraClassName = isCompact ? 'max-sm:hidden' : '';

  return (
    <header className="border-b border-white/10 bg-white/[0.03] md:backdrop-blur-md">
      <div className="mx-auto grid max-w-2xl grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-2 px-4 py-3 max-[374px]:gap-x-2 sm:grid-cols-[auto_1fr_auto_auto] sm:gap-y-0">
        <span
          aria-hidden="true"
          className="relative grid size-11 place-items-center rounded-xl bg-gradient-to-br from-indigo-500 to-violet-700 text-white shadow-[0_0_24px_-4px_rgb(99_102_241/0.8)] sm:row-span-2"
        >
          <Gamepad2Icon className="size-6" />
          <ZapIcon className="absolute -right-1.5 -top-1.5 size-5 fill-warning text-background" />
        </span>
        <h1 className="text-xl font-bold max-[374px]:text-base">
          Piphop<span className="text-accent-foreground">topup</span>
        </h1>
        <Badge variant="success" className={`gap-2 sm:row-span-2 ${extraClassName}`}>
          <span aria-hidden="true" className="relative size-2 rounded-full bg-success">
            <span className="absolute inset-0 animate-ping rounded-full bg-success" />
          </span>
          {km.checkout.live}
        </Badge>
        {/* On a phone this line shares the second row with the link, because the first row is full. */}
        <p
          className={`col-span-2 text-balance text-xs text-muted-foreground sm:col-span-1 sm:col-start-2 ${extraClassName}`}
        >
          {km.checkout.tagline}
        </p>
        <Button
          asChild
          variant="outline"
          size="md"
          className="justify-self-end px-3 text-sm sm:col-start-4 sm:row-span-2 sm:row-start-1"
        >
          <NavLink to="/my-orders">
            <ReceiptTextIcon aria-hidden="true" />
            {km.myOrders.title}
          </NavLink>
        </Button>
      </div>
    </header>
  );
}
