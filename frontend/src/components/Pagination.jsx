import kmAdmin from '../locales/kmAdmin';
import Button from './Button';

/**
 * For the lists of the admin panel. Shows nothing when everything fits on one page.
 */
export default function Pagination({ page, lastPage, onPageChange }) {
  if (lastPage <= 1) {
    return null;
  }

  return (
    <nav aria-label={kmAdmin.common.pages} className="flex items-center justify-between gap-3">
      <Button size="small" variant="secondary" disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
        {kmAdmin.common.previousPage}
      </Button>
      <p className="text-sm text-slate-600">{kmAdmin.common.pageOf(page, lastPage)}</p>
      <Button size="small" variant="secondary" disabled={page >= lastPage} onClick={() => onPageChange(page + 1)}>
        {kmAdmin.common.nextPage}
      </Button>
    </nav>
  );
}
