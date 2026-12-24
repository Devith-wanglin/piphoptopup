import km from '../../../locales/km';
import InfoModal from '../InfoModal';
import AccountCheck from './AccountCheck';
import Steps from './Steps';

/**
 * Two ways to check an account: by its username here, or in the settings of Roblox. Only the settings say what kind of
 * account it is. The account that was found here is also used on the page.
 */
export default function CheckAccountModal({ lookup, onClose }) {
  return (
    <InfoModal
      title={km.robloxAccount.checkMine}
      doneLabel={lookup.account && km.robloxAccount.use}
      onClose={onClose}
    >
      <div className="flex flex-col gap-3">
        <label htmlFor="checked-username" className="text-sm font-medium">
          {km.roblox.username}
        </label>
        <AccountCheck id="checked-username" lookup={lookup} />
      </div>
      <div className="space-y-3 border-t border-white/10 pt-4">
        <h3 className="font-semibold">{km.robloxAccount.lookYourself}</h3>
        <Steps steps={km.robloxAccount.settingsSteps} />
        <p className="text-sm text-muted-foreground">{km.robloxAccount.limits}</p>
      </div>
    </InfoModal>
  );
}
