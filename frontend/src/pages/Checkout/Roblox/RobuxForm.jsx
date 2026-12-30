import { CircleHelpIcon, ImageIcon } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import useRobloxAccount from '../../../hooks/useRobloxAccount';
import useRobloxGroups from '../../../hooks/useRobloxGroups';
import km from '../../../locales/km';
import { GROUP, INSTANT } from '../../../utils/robux';
import CtaButton from '../CtaButton';
import AccountCheck from './AccountCheck';
import AgeField from './AgeField';
import CheckAccountModal from './CheckAccountModal';
import EligibilityCard from './EligibilityCard';
import ExampleProfileModal from './ExampleProfileModal';
import FindUsernameModal from './FindUsernameModal';
import GroupMembership from './GroupMembership';
import RobuxStock from './RobuxStock';
import RouteGuide from './RouteGuide';

const MODALS = { check: CheckAccountModal, example: ExampleProfileModal, username: FindUsernameModal };

const PILL = 'flex-auto gap-1.5 rounded-full px-2.5 text-xs sm:flex-none sm:px-4 sm:text-sm';

/**
 * Robux cannot be taken back from a wrong account. So the customer reads which accounts can get them, and sees the
 * avatar and the name of the account, before there is anything to buy. The username stays when the customer chooses another
 * route.
 */
export default function RobuxForm({ game, route, initialPlayer, isInStock, onConfirm }) {
  const lookup = useRobloxAccount(initialPlayer);
  const membership = useRobloxGroups(route === GROUP && isInStock ? lookup.account?.playerId : null);
  const [confirmedAge, setConfirmedAge] = useState(null);
  const [hasTried, setHasTried] = useState(false);
  const [openModal, setOpenModal] = useState(null);

  const isInstant = route === INSTANT;
  // Roblox sends transfers only to accounts that passed its age check. The shop asks for 18 years or older. The other routes
  // have the age of the gift cards. Who has confirmed 16 has not confirmed 18.
  const minAge = isInstant ? 18 : 16;
  const isAgeConfirmed = confirmedAge === minAge;

  const Modal = MODALS[openModal];
  const whyBlocked =
    (!isInStock && km.robux.outOfStock) ||
    (!lookup.account && km.robloxAccount.checkFirst) ||
    (route === GROUP && !membership.groups?.can_receive && km.robuxGroup.needed);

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

    onConfirm({
      ...lookup.account,
      ageVerified: true,
      robuxRoute: route,
      // One group sends the whole order, and the groups of this customer can have less than all groups together.
      maxRobux: route === GROUP ? membership.groups.max_robux : null,
    });
  };

  return (
    <div className="flex animate-rise flex-col gap-4 sm:gap-5">
      <RobuxStock isInStock={isInStock} isInstant={isInstant} groupUrl={game.robux_send.group_url} />
      {isInstant ? <EligibilityCard onCheck={() => setOpenModal('check')} /> : <RouteGuide route={route} />}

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
        <AccountCheck id="username" lookup={lookup} isInstant={isInstant}>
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
      {route === GROUP && <GroupMembership membership={membership} />}

      <form noValidate onSubmit={handleSubmit} className="flex flex-col gap-4">
        <AgeField
          minAge={minAge}
          isConfirmed={isAgeConfirmed}
          hasError={hasTried && !isAgeConfirmed}
          onChange={(isChecked) => setConfirmedAge(isChecked ? minAge : null)}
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
