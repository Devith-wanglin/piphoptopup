import km from '../../../locales/km';
import InfoModal from '../InfoModal';
import ProfileDrawing from './ProfileDrawing';
import Steps from './Steps';

/** Where the username is in Roblox. Many players only know their display name, and that one belongs to nobody. */
export default function FindUsernameModal({ onClose }) {
  return (
    <InfoModal title={km.robloxAccount.whereIsUsername} doneLabel={km.common.understood} onClose={onClose}>
      <ProfileDrawing hasLabels />
      <Steps steps={km.robloxAccount.findSteps} />
      <p className="text-sm text-muted-foreground">{km.robloxAccount.findInSettings}</p>
    </InfoModal>
  );
}
