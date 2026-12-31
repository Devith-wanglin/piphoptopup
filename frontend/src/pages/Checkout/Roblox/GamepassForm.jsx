import { ExternalLinkIcon, TicketIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field';
import CopyButton from '../../../components/CopyButton';
import IconInput from '../../../components/IconInput';
import km from '../../../locales/km';
import { getRobuxAmount } from '../../../utils/robux';
import Steps from './Steps';

const DASHBOARD_URL = 'https://create.roblox.com/dashboard/creations';

/**
 * The gamepass that a seller buys from the customer. It must have exactly this price, so it depends on the package. The
 * server checks it with Roblox before there is anything to pay.
 */
export default function GamepassForm({ pkg, value, hasError, disabled, onChange, ref }) {
  const price = pkg.gamepass_price_robux;

  return (
    <section
      aria-labelledby="gamepass"
      className="flex animate-rise flex-col gap-4 rounded-2xl border border-amber-500/30 bg-amber-950/20 p-4"
    >
      <h3 id="gamepass" className="flex items-center gap-2 font-semibold text-amber-100">
        <TicketIcon aria-hidden="true" className="size-5 shrink-0 text-amber-300" />
        {km.gamepass.title}
      </h3>
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-white/10 bg-black/40 p-3">
        <p>
          <span className="block text-sm text-muted-foreground">{km.gamepass.price}</span>
          <span className="text-2xl font-bold tabular-nums">{price.toLocaleString('en-US')} Robux</span>
        </p>
        <CopyButton text={String(price)} label={km.gamepass.copyPrice} failedHint={km.gamepass.copyFailed} />
      </div>
      <p className="text-sm text-muted-foreground">{km.gamepass.why(getRobuxAmount(pkg.sku).toLocaleString('en-US'))}</p>
      <Steps steps={km.gamepass.steps(price)} />
      <Button asChild variant="outline" size="lg" className="w-full px-4">
        <a href={DASHBOARD_URL} target="_blank" rel="noreferrer">
          {km.gamepass.openDashboard}
          <ExternalLinkIcon aria-hidden="true" />
        </a>
      </Button>
      <Field data-invalid={hasError} className="gap-2">
        <FieldLabel htmlFor="gamepass-link">{km.gamepass.link}</FieldLabel>
        <IconInput
          ref={ref}
          id="gamepass-link"
          icon={TicketIcon}
          type="text"
          placeholder="https://www.roblox.com/game-pass/..."
          autoComplete="off"
          autoCapitalize="none"
          spellCheck={false}
          value={value}
          disabled={disabled}
          aria-invalid={hasError}
          aria-describedby={hasError ? 'gamepass-link-error' : 'gamepass-link-hint'}
          onChange={(event) => onChange(event.target.value)}
        />
        {hasError ? (
          <FieldError id="gamepass-link-error">{km.gamepass.linkRule}</FieldError>
        ) : (
          <FieldDescription id="gamepass-link-hint">{km.gamepass.linkHint}</FieldDescription>
        )}
      </Field>
    </section>
  );
}
