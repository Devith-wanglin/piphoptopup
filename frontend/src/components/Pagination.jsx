import Button from './Button';

/**
 * Shows nothing when everything fits on one page.
 */
export default function Pagination({ page, lastPage, onPageChange }) {
  if (lastPage <= 1) {
    return null;
  }

  return (
    <nav aria-label="Pages" className="flex items-center justify-between gap-3">
      <Button size="small" variant="secondary" disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
        Previous
      </Button>
      <p className="text-sm text-slate-600">
        Page {page} of {lastPage}
      </p>
      <Button size="small" variant="secondary" disabled={page >= lastPage} onClick={() => onPageChange(page + 1)}>
        Next
      </Button>
    </nav>
  );
}
