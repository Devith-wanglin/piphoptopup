import { CheckIcon } from 'lucide-react';
import { AnimatedBackground } from '@/components/ui/animated-background';
import { cn } from '@/lib/utils';

/**
 * A card that is a radio button. The real button is hidden in it, so phones, keyboards and screen readers know all cards
 * with the same `name` as one choice. The cards need an AnimatedBackgroundGroup around them: the glowing frame glides
 * from the old to the new selected card.
 */
export default function ChoiceCard({ isSelected, disabled, onSelect, className, children, ...inputProps }) {
  return (
    <label
      className={cn(
        'relative isolate flex cursor-pointer flex-col rounded-2xl border border-white/10 bg-white/[0.04] transition-transform duration-300 ease-spring active:scale-[0.97] mouse:hover:scale-[1.03]',
        // The frame passes over the other cards, not behind them.
        isSelected && 'z-10',
        disabled && 'pointer-events-none opacity-60',
        className,
      )}
    >
      <input
        {...inputProps}
        type="radio"
        checked={isSelected}
        disabled={disabled}
        onChange={onSelect}
        // Keeps the card that a keyboard user reaches above the bar with the pay button.
        className="peer sr-only scroll-mb-64"
      />
      {isSelected && (
        <AnimatedBackground className="-inset-px border-2 border-ring bg-primary/10 shadow-[0_0_32px_-6px_rgb(129_140_248/0.9)]" />
      )}
      <span
        aria-hidden="true"
        className="pointer-events-none absolute -inset-1 rounded-[1.25rem] ring-ring peer-focus-visible:outline-none peer-focus-visible:ring-2"
      />
      <span
        aria-hidden="true"
        className="absolute -right-1.5 -top-1.5 grid size-6 scale-0 place-items-center rounded-full bg-primary text-primary-foreground opacity-0 shadow-lg transition-[transform,opacity] duration-300 ease-spring peer-checked:scale-100 peer-checked:opacity-100"
      >
        <CheckIcon className="size-4" strokeWidth={3} />
      </span>
      {children}
    </label>
  );
}
