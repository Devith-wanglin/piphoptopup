import { XIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import Modal from '../../components/Modal';
import km from '../../locales/km';

/** Closing it this way, and not by removing it, gives the focus back to the button that opened the window. */
const closeModal = (event) => event.currentTarget.closest('dialog').close();

/**
 * A window with something to read. `doneLabel` is for the button at its end.
 */
export default function InfoModal({ title, doneLabel, onClose, children }) {
  return (
    <Modal title={<span className="block pr-10">{title}</span>} onClose={onClose}>
      <Button
        variant="ghost"
        size="icon"
        aria-label={km.common.close}
        onClick={closeModal}
        className="absolute right-3 top-3 !mt-0 size-10 rounded-full"
      >
        <XIcon aria-hidden="true" className="!size-5" />
      </Button>
      {children}
      {doneLabel && (
        <Button variant="cta" size="lg" className="w-full" onClick={closeModal}>
          {doneLabel}
        </Button>
      )}
    </Modal>
  );
}
