import { useCallback, useState } from 'react';
import { showPin } from '../../api/orders';
import Button from '../../components/Button';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';

const REDEEM_URL = 'https://www.roblox.com/redeem';

/**
 * The gift card code of a completed Roblox order. A new order removes this one from the device, and the code with it.
 * So the customer has to confirm first that the code is saved.
 */
export default function GiftCardPin({ order, onNewOrder }) {
  const { order_number: orderNumber, public_token: publicToken } = order;
  const load = useCallback(() => showPin(orderNumber, publicToken), [orderNumber, publicToken]);
  const { data: pin, error, isLoading, reload } = useFetch(load);
  const [isCopied, setIsCopied] = useState(false);
  const [isSaved, setIsSaved] = useState(false);

  if (!pin) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  const handleCopy = async () => {
    try {
      await navigator.clipboard.writeText(pin.code);
      setIsCopied(true);
    } catch {
      // The browser does not allow it. One tap on the code selects all of it.
      setIsCopied(false);
    }
  };

  return (
    <div className="space-y-4">
      <div className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-center">
        <p className="text-sm text-emerald-900">Your ${Number(pin.value_usd)} Roblox gift card code</p>
        <p data-testid="pin" className="select-all break-all font-mono text-2xl font-bold tracking-wider">
          {pin.code}
        </p>
        <Button variant="secondary" onClick={handleCopy}>
          {isCopied ? 'Copied' : 'Copy code'}
        </Button>
      </div>
      <p className="text-sm text-slate-600">
        Log in to Roblox and enter the code at{' '}
        <a href={REDEEM_URL} target="_blank" rel="noreferrer" className="font-semibold text-indigo-700 underline">
          roblox.com/redeem
        </a>
        . Do not show it to anyone: whoever has the code can use it.
      </p>
      <label className="flex items-center gap-3 py-1 text-sm">
        <input
          type="checkbox"
          checked={isSaved}
          onChange={(event) => setIsSaved(event.target.checked)}
          className="h-5 w-5 shrink-0 accent-indigo-600"
        />
        I saved my code. This page will not show it again.
      </label>
      <Button disabled={!isSaved} onClick={onNewOrder}>
        Buy again
      </Button>
    </div>
  );
}
