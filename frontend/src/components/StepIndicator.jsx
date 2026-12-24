import km from '../locales/km';

export default function StepIndicator({ steps, current }) {
  return (
    <ol aria-label={km.checkout.stepsLabel} className="flex gap-2">
      {steps.map((label, index) => {
        const number = index + 1;
        const isReached = number <= current;

        return (
          <li key={label} aria-current={number === current ? 'step' : undefined} className="flex-1">
            <span className={`block h-1.5 rounded-full ${isReached ? 'bg-indigo-600' : 'bg-slate-300'}`} />
            <span
              className={`mt-1.5 block text-xs ${number === current ? 'font-semibold text-indigo-700' : 'text-slate-600'}`}
            >
              {number}. {label}
            </span>
          </li>
        );
      })}
    </ol>
  );
}
