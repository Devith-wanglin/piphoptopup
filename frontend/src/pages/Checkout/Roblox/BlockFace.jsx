/** The head of a figure made of blocks. Our own drawing, not a character of Roblox. */
export default function BlockFace({ className }) {
  return (
    <svg viewBox="0 0 48 48" aria-hidden="true" className={className}>
      <path fill="#334155" d="M0 0h48v48H0z" />
      <path fill="#2563eb" d="M8 48v-6a5 5 0 0 1 5-5h22a5 5 0 0 1 5 5v6z" />
      <rect x="12" y="12" width="24" height="25" rx="5" fill="#fcd34d" />
      <path fill="#78350f" d="M10 17c0-7 5-10 14-10s14 3 14 10l-3 1-3-4H16l-3 4z" />
      <path fill="#1e293b" d="M18 21h3v5h-3zM27 21h3v5h-3z" />
      <path fill="none" stroke="#1e293b" strokeLinecap="round" strokeWidth="2" d="M19 30.5c2.5 2.5 7.5 2.5 10 0" />
    </svg>
  );
}
