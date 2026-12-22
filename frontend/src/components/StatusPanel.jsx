import Spinner from './Spinner';

const TONES = {
  progress: 'bg-indigo-100 text-indigo-700',
  success: 'bg-emerald-100 text-emerald-700',
  warning: 'bg-amber-100 text-amber-800',
};

const ICONS = { progress: <Spinner />, success: '✓', warning: '!' };

export default function StatusPanel({ tone, title, children }) {
  return (
    <div className="space-y-4">
      <div role="status" className="flex flex-col items-center gap-3 text-center">
        <span
          aria-hidden="true"
          className={`flex h-14 w-14 items-center justify-center rounded-full text-2xl font-bold ${TONES[tone]}`}
        >
          {ICONS[tone]}
        </span>
        <h2 className="text-lg font-bold">{title}</h2>
      </div>
      {children}
    </div>
  );
}
