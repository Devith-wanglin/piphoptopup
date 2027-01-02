import { useState } from 'react';
import { Button } from '@/components/ui/button';
import useCreateOrder from '../../hooks/useCreateOrder';
import km from '../../locales/km';
import CheckboxCard from './CheckboxCard';
import CtaButton from './CtaButton';
import ErrorAlert from './ErrorAlert';

/**
 * Lets the customer start over, but only after they confirm that this order was not paid. With the `request` of an
 * expired order, one more tap gets a new KHQR for the same player and package.
 */
export default function NewOrderPrompt({
  warning = km.newOrder.dontPayTwice,
  confirmation = km.newOrder.notPaid,
  request,
  onRenewed,
  onConfirm,
}) {
  const [isConfirmed, setIsConfirmed] = useState(false);
  const { create, error, isCreating } = useCreateOrder(onRenewed);

  return (
    <div className="space-y-3 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm">
      <p className="font-semibold text-amber-300">{warning}</p>
      <CheckboxCard checked={isConfirmed} disabled={isCreating} onCheckedChange={setIsConfirmed}>
        {confirmation}
      </CheckboxCard>
      {error && <ErrorAlert error={error} />}
      {request ? (
        <>
          <CtaButton disabled={!isConfirmed} isLoading={isCreating} onClick={() => create(request)}>
            {isCreating ? km.packages.creatingOrder : km.newOrder.renew}
          </CtaButton>
          <Button
            type="button"
            variant="outline"
            size="lg"
            disabled={!isConfirmed || isCreating}
            onClick={onConfirm}
            className="w-full px-4"
          >
            {km.newOrder.change}
          </Button>
        </>
      ) : (
        <CtaButton disabled={!isConfirmed} onClick={onConfirm}>
          {km.newOrder.create}
        </CtaButton>
      )}
    </div>
  );
}
