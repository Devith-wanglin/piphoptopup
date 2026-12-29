import { Button } from '@/components/ui/button';
import km from '../locales/km';

/**
 * For the lists of the admin panel and the order history. Shows nothing when everything fits on one page.
 */
export default function Pagination({ page, lastPage, onPageChange }) {
  if (lastPage <= 1) {
    return null;
  }

  return (
    <nav aria-label={km.common.pages} className="flex items-center justify-between gap-3">
      <Button size="md" variant="outline" disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
        {km.common.previousPage}
      </Button>
      <p className="text-sm text-muted-foreground">{km.common.pageOf(page, lastPage)}</p>
      <Button size="md" variant="outline" disabled={page >= lastPage} onClick={() => onPageChange(page + 1)}>
        {km.common.nextPage}
      </Button>
    </nav>
  );
}
