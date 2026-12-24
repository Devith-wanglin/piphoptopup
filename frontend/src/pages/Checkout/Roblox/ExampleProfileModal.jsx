import { CheckIcon } from 'lucide-react';
import km from '../../../locales/km';
import InfoModal from '../InfoModal';
import ProfileDrawing from './ProfileDrawing';

/** What the profile of an account looks like that can get Robux. */
export default function ExampleProfileModal({ onClose }) {
  return (
    <InfoModal title={km.robloxAccount.exampleTitle} doneLabel={km.common.understood} onClose={onClose}>
      <ProfileDrawing />
      <ul className="space-y-2 text-sm">
        {km.robloxAccount.exampleSigns.map((sign) => (
          <li key={sign} className="flex gap-2">
            <CheckIcon aria-hidden="true" className="mt-1 size-4 shrink-0 text-success" strokeWidth={3} />
            <span className="min-w-0">{sign}</span>
          </li>
        ))}
      </ul>
      <p className="text-xs text-muted-foreground">{km.robloxAccount.drawingHint}</p>
    </InfoModal>
  );
}
