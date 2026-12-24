import { useEffect, useId, useRef } from 'react';

/**
 * Render it only while it is open. The browser keeps the focus inside, and Esc closes it.
 * `isLocked` keeps it open while something is being saved, so that an error is always seen.
 * `!m-auto` centers it even inside a `space-y-*` parent, which sets the margins of its children.
 */
export default function Modal({ title, isLocked = false, onClose, children }) {
  const dialogRef = useRef(null);
  const titleId = useId();

  useEffect(() => {
    // React may run effects twice, and an open dialog cannot be opened again.
    if (!dialogRef.current.open) {
      dialogRef.current.showModal();
    }
  }, []);

  return (
    <dialog
      ref={dialogRef}
      aria-labelledby={titleId}
      onCancel={(event) => isLocked && event.preventDefault()}
      onClose={onClose}
      className="!m-auto w-[calc(100%-2rem)] max-w-lg space-y-4 overscroll-contain rounded-2xl bg-card p-4 text-card-foreground shadow-xl backdrop:bg-slate-900/50 dark:border dark:border-white/10 dark:backdrop:bg-black/70 sm:p-6"
    >
      <h2 id={titleId} className="text-lg font-bold">
        {title}
      </h2>
      {children}
    </dialog>
  );
}
