import { CheckIcon, GemIcon, QrCodeIcon, UserCheckIcon } from 'lucide-react';
import km from '../locales/km';

const ICONS = [UserCheckIcon, GemIcon, QrCodeIcon];

const CIRCLES = {
  done: 'border-primary bg-primary text-primary-foreground',
  current: 'border-ring bg-secondary text-accent-foreground',
  next: 'border-white/15 bg-secondary text-muted-foreground',
};

const getState = (number, current) => {
  if (number === current) {
    return 'current';
  }

  return number < current ? 'done' : 'next';
};

/** With `isCompact` a phone only shows the circles. The names are still there for screen readers. */
export default function StepIndicator({ steps, current, isCompact = false }) {
  return (
    <ol aria-label={km.checkout.stepsLabel} className="grid grid-cols-3 text-center text-xs sm:text-sm">
      {steps.map((label, index) => {
        const number = index + 1;
        const state = getState(number, current);
        const isCurrent = state === 'current';
        const isDone = state === 'done';
        const Icon = isDone ? CheckIcon : ICONS[index];

        return (
          <li
            key={label}
            aria-current={isCurrent ? 'step' : undefined}
            className="relative flex flex-col items-center gap-2"
          >
            {/* The line from the step before. It fills up when the customer reaches this step. */}
            {index > 0 && (
              <span
                aria-hidden="true"
                className={`absolute right-1/2 top-[1.3125rem] h-0.5 w-full bg-white/10 ${isCompact ? 'max-sm:top-[0.8125rem]' : ''}`}
              >
                <span
                  className={`block h-full origin-left bg-primary transition-transform duration-500 ${state === 'next' ? 'scale-x-0' : 'scale-x-100'}`}
                />
              </span>
            )}
            <span
              aria-hidden="true"
              className={`relative z-10 grid size-11 place-items-center rounded-full border-2 ${isCompact ? 'max-sm:size-7' : ''} ${CIRCLES[state]}`}
            >
              <span
                className={`absolute -inset-1.5 rounded-full border border-ring/50 shadow-[0_0_28px_rgb(99_102_241/0.7)] transition-[transform,opacity] duration-500 ease-spring ${isCurrent ? 'scale-100 opacity-100' : 'scale-75 opacity-0'}`}
              />
              <Icon key={isDone} className={`size-5 animate-pop ${isCompact ? 'max-sm:size-4' : ''}`} />
            </span>
            <span
              className={`${isCurrent ? 'font-semibold text-foreground' : 'text-muted-foreground'} ${isCompact ? 'max-sm:sr-only' : ''}`}
            >
              {number}. {label}
              {isDone && <span className="sr-only"> {km.checkout.stepDone}</span>}
            </span>
          </li>
        );
      })}
    </ol>
  );
}
