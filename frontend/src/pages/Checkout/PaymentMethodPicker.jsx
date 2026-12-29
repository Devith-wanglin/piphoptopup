import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import ChoiceCard from '../../components/ChoiceCard';
import km from '../../locales/km';
import { PAYMENT_BRANDS } from '../../utils/paymentMethods';

export default function PaymentMethodPicker({ methods, value, disabled, onChange }) {
  return (
    <div className="flex flex-col gap-3">
      <h2 id="payment-method" className="text-lg font-semibold">
        {km.paymentMethod.title}
      </h2>
      <AnimatedBackgroundGroup>
        <div role="radiogroup" aria-labelledby="payment-method" className="grid gap-2.5 sm:grid-cols-2 sm:gap-4">
          {methods.map((method) => {
            const { name, mark, className } = PAYMENT_BRANDS[method];

            return (
              <ChoiceCard
                key={method}
                name="payment-method"
                value={method}
                isSelected={method === value}
                disabled={disabled}
                onSelect={() => onChange(method)}
                aria-labelledby={`payment-${method}`}
                aria-describedby={`payment-${method}-text`}
                className="flex-row items-center gap-3 p-3 sm:p-4"
              >
                <span
                  aria-hidden="true"
                  className={`grid size-12 shrink-0 place-items-center rounded-xl text-xs font-extrabold text-white ${className}`}
                >
                  {mark}
                </span>
                <span className="min-w-0">
                  <span id={`payment-${method}`} className="block font-semibold">
                    {name}
                  </span>
                  <span id={`payment-${method}-text`} className="block text-xs text-muted-foreground">
                    {km.paymentMethod[method]}
                  </span>
                </span>
              </ChoiceCard>
            );
          })}
        </div>
      </AnimatedBackgroundGroup>
    </div>
  );
}
