import { CheckIcon, CopyIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import km from '../locales/km';

const SHOW_COPIED_MS = 3_000;

/**
 * Copies `text` and says whether it worked. The clipboard only exists on https and localhost, and some browsers
 * refuse it, for example those inside other apps. Then `failedHint` tells how to get the text without the button.
 */
export default function CopyButton({ text, label, failedHint = km.copy.failed, className }) {
  // null, 'copied' or 'failed'.
  const [result, setResult] = useState(null);

  // Several texts can be copied on one page, so the button does not say "copied" forever.
  useEffect(() => {
    if (result !== 'copied') {
      return undefined;
    }
    const timer = setTimeout(() => setResult(null), SHOW_COPIED_MS);

    return () => clearTimeout(timer);
  }, [result]);

  const handleCopy = async () => {
    setResult(null);
    try {
      await navigator.clipboard.writeText(text);
      setResult('copied');
    } catch {
      setResult('failed');
    }
  };

  const Icon = result === 'copied' ? CheckIcon : CopyIcon;

  return (
    <div className={className}>
      <Button variant="outline" size="md" onClick={handleCopy} className="w-full text-foreground">
        <Icon key={result} aria-hidden="true" className={result === 'copied' ? 'animate-pop text-success' : undefined} />
        {result === 'copied' ? km.copy.copied : label}
      </Button>
      {/* Always there, because screen readers only read changes of an element that they already know. */}
      <p role="status" className={result === 'failed' ? 'mt-2 text-sm text-destructive' : 'sr-only'}>
        {result === 'copied' && km.copy.copied}
        {result === 'failed' && failedHint}
      </p>
    </div>
  );
}
