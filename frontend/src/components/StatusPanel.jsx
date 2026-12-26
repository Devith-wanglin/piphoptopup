import { CheckIcon, TriangleAlertIcon } from 'lucide-react';
import { Spinner } from '@/components/ui/spinner';

const TONES = {
  progress: { Icon: Spinner, className: 'border-ring/40 bg-primary/15 text-ring' },
  success: {
    Icon: CheckIcon,
    className: 'border-success/50 bg-success/15 text-emerald-300 shadow-[0_0_40px_-4px_rgb(16_185_129/0.6)]',
  },
  warning: { Icon: TriangleAlertIcon, className: 'border-warning/40 bg-warning/15 text-warning' },
};

// Little papers that fly out once when something worked. They end invisible.
const CONFETTI = [
  'bg-warning [--burst-x:-7rem] [--burst-y:-3.5rem] [--burst-turn:200deg]',
  'bg-ring [--burst-x:-5rem] [--burst-y:-5.5rem] [--burst-turn:-160deg]',
  'bg-success [--burst-x:-2rem] [--burst-y:-6.5rem] [--burst-turn:240deg]',
  'bg-rose-400 [--burst-x:2rem] [--burst-y:-6.5rem] [--burst-turn:-220deg]',
  'bg-warning [--burst-x:5rem] [--burst-y:-5.5rem] [--burst-turn:180deg]',
  'bg-ring [--burst-x:7rem] [--burst-y:-3.5rem] [--burst-turn:-200deg]',
  'bg-success [--burst-x:-7.5rem] [--burst-y:1rem] [--burst-turn:120deg]',
  'bg-rose-400 [--burst-x:7.5rem] [--burst-y:1rem] [--burst-turn:-120deg]',
];

export default function StatusPanel({ tone, title, english, children }) {
  const { Icon, className } = TONES[tone];

  return (
    <div className="space-y-4">
      <div role="status" className="flex flex-col items-center gap-4 pt-2 text-center">
        <span aria-hidden="true" className="relative">
          {tone === 'success' &&
            CONFETTI.map((piece) => (
              <span key={piece} className={`absolute left-7 top-7 h-3 w-1.5 animate-burst rounded-sm ${piece}`} />
            ))}
          <span className={`relative grid size-16 animate-pop place-items-center rounded-full border-2 ${className}`}>
            <Icon className="size-7" />
          </span>
        </span>
        <div className="space-y-1">
          <h2 className="text-lg font-bold">{title}</h2>
          {english && (
            <p lang="en" className="text-sm text-muted-foreground">
              {english}
            </p>
          )}
        </div>
      </div>
      {children}
    </div>
  );
}
