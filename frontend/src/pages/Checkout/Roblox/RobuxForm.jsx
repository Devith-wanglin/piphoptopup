import { CircleHelpIcon, ImageIcon } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import useRobloxAccount from '../../../hooks/useRobloxAccount';
import km from '../../../locales/km';
import CtaButton from '../CtaButton';
import AccountCheck from './AccountCheck';
import AgeField from './AgeField';
import CheckAccountModal from './CheckAccountModal';
import EligibilityCard from './EligibilityCard';
import ExampleProfileModal from './ExampleProfileModal';
import FindUsernameModal from './FindUsernameModal';
import RobuxStock from './RobuxStock';

const MODALS = { check: CheckAccountModal, example: ExampleProfileModal, username: FindUsernameModal };

const PILL = 'flex-auto gap-1.5 rounded-full px-2.5 text-xs sm:flex-none sm:px-4 sm:text-sm';

/**
 * Robux cannot be taken back from a wrong account. So the customer reads which accounts can get them, and sees the
 * avatar and the name of the account, before there is anything to buy.
 */
export default function RobuxForm({ game, initialPlayer, onConfirm }) {
  const { in_stock: isInStock, group_url: groupUrl } = game.robux_send;
  const lookup = useRobloxAccount(initialPlayer);
  const [isAgeConfirmed, setIsAgeConfirmed] = useState(false);
  const [hasTried, setHasTried] = useState(false);
  const [openModal, setOpenModal] = useState(null);

  const Modal = MODALS[openModal];
  const whyBlocked = (!isInStock && km.robux.outOfStock) || (!lookup.account && km.robloxAccount.checkFirst);

  const handleSubmit = (event) => {
    event.preventDefault();
    // The Enter key in the checkbox sends the form even while the button is disabled.
    if (whyBlocked) {
      return;
    }

    setHasTried(true);
    if (!isAgeConfirmed) {
      event.currentTarget.elements.age.focus();
      return;
    }

    onConfirm({ ...lookup.account, ageVerified: true });
  };

  return (
    <div className="flex animate-rise flex-col gap-4 sm:gap-5">
      <RobuxStock isInStock={isInStock} groupUrl={groupUrl} />
      <EligibilityCard onCheck={() => setOpenModal('check')} />

      <div className="flex flex-col gap-3.5 rounded-2xl border border-white/10 bg-white/[0.04] p-4">
        <div className="flex gap-3">
          <span
            aria-hidden="true"
            className="grid size-8 shrink-0 place-items-center rounded-full bg-amber-400 font-bold text-slate-950"
          >
            1
          </span>
          <div className="min-w-0">
            <h3 className="font-semibold">
              <label htmlFor="username">USERNAME ROBLOX</label>
            </h3>
            <p className="text-sm text-muted-foreground">{km.robloxAccount.enterUsername}</p>
          </div>
        </div>
        <AccountCheck id="username" lookup={lookup}>
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" size="md" className={PILL} onClick={() => setOpenModal('example')}>
              <ImageIcon aria-hidden="true" />
              {km.robloxAccount.seeExample}
            </Button>
            <Button variant="outline" size="md" className={PILL} onClick={() => setOpenModal('username')}>
              <CircleHelpIcon aria-hidden="true" />
              {km.robloxAccount.whereIsUsername}
            </Button>
          </div>
        </AccountCheck>
        <p className="text-xs text-muted-foreground">{km.roblox.passwordHint}</p>
      </div>

      <form noValidate onSubmit={handleSubmit} className="flex flex-col gap-4">
        {/* Roblox sends transfers only to accounts that passed its age check. The shop asks for 18 years or older. */}
        <AgeField
          minAge={18}
          isConfirmed={isAgeConfirmed}
          hasError={hasTried && !isAgeConfirmed}
          onChange={setIsAgeConfirmed}
        />
        <CtaButton type="submit" disabled={Boolean(whyBlocked)} aria-describedby="why-blocked">
          {km.packages.choose}
        </CtaButton>
        <p id="why-blocked" className="text-center text-sm text-muted-foreground empty:hidden">
          {whyBlocked}
        </p>
      </form>

      {Modal && <Modal lookup={lookup} onClose={() => setOpenModal(null)} />}
    </div>
  );
}
