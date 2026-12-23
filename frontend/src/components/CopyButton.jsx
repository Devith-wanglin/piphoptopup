import { CheckIcon, CopyIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import km from '../locales/km';
import Button from './Button';

const SHOW_COPIED_MS = 3_000;

/**
 * Copies `text` and says whether it worked. The clipboard only exists on https and localhost, and some browsers
 * refuse it, for example those inside other apps. Then `failedHint` tells how to get the text without the button.
 */
export default function CopyButton({ text, label, failedHint = km.copy.failed, size = 'small', className }) {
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
      <Button size={size} variant="secondary" onClick={handleCopy}>
        <Icon aria-hidden="true" className="h-4 w-4 shrink-0" />
        {result === 'copied' ? km.copy.copied : label}
      </Button>
      {/* Always there, because screen readers only read changes of an element that they already know. */}
      <p role="status" className={result === 'failed' ? 'mt-2 text-sm text-red-700' : 'sr-only'}>
        {result === 'copied' && km.copy.copied}
        {result === 'failed' && failedHint}
      </p>
    </div>
  );
}
