import { Spinner } from '@/components/ui/spinner';
import km from '../../locales/km';

export default function Loading() {
  return (
    <p role="status" className="flex items-center gap-2 py-6 text-muted-foreground">
      <Spinner aria-hidden="true" /> {km.common.loading}
    </p>
  );
}
