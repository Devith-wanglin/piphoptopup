import { formatStatus } from '../../utils/format';

const TONES = {
  paid: 'bg-sky-100 text-sky-800',
  processing: 'bg-sky-100 text-sky-800',
  completed: 'bg-emerald-100 text-emerald-800',
  manual_review: 'bg-amber-100 text-amber-900',
  failed: 'bg-red-100 text-red-800',
};

export default function StatusBadge({ status }) {
  return (
    <span
      className={`inline-block whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold ${TONES[status] ?? 'bg-slate-100 text-slate-700'}`}
    >
      {formatStatus(status)}
    </span>
  );
}
