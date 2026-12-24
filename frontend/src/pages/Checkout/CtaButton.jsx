import { ArrowRightIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

/**
 * The button that leads on to the next step. While something is loading, it cannot be pressed again.
 */
export default function CtaButton({ isLoading = false, disabled = false, children, ...props }) {
  const isDisabled = disabled || isLoading;

  return (
    <Button type="button" variant="cta" size="lg" disabled={isDisabled} className="w-full px-4" {...props}>
      {/* The light that passes over the button. Not `before:`, because then Tailwind also animates `content`,
          and the browser would have to draw every picture of it on the main thread. */}
      {!isDisabled && (
        <span
          aria-hidden="true"
          className="absolute inset-0 -z-10 animate-sheen bg-gradient-to-r from-transparent via-white/[0.09] to-transparent"
        />
      )}
      {isLoading && <Spinner aria-hidden="true" />}
      {children}
      {!isLoading && (
        <ArrowRightIcon
          aria-hidden="true"
          className="transition-transform duration-300 ease-spring mouse:group-hover/cta:translate-x-1"
        />
      )}
    </Button>
  );
}
