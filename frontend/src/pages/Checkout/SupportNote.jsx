import { MessageCircleIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import km from '../../locales/km';

/**
 * The button to the support, on every step. A customer with an order reads that the support needs its number,
 * also when no VITE_SUPPORT_URL is set and there is no button.
 */
export default function SupportNote({ hasOrder = false }) {
  const supportUrl = import.meta.env.VITE_SUPPORT_URL;

  if (!supportUrl && !hasOrder) {
    return null;
  }

  return (
    <div className="flex flex-col gap-3 text-sm text-muted-foreground">
      <p>
        {km.support.needHelp} {hasOrder && km.support.sendNumber}
      </p>
      {supportUrl && (
        <Button asChild variant="outline" size="lg" className="text-foreground">
          <a href={supportUrl} target="_blank" rel="noreferrer">
            <MessageCircleIcon aria-hidden="true" />
            {km.support.contact}
          </a>
        </Button>
      )}
    </div>
  );
}
