// Our own drawings, not the logos of the games. Flat facets need no gradients, and so no ids that could clash.
const EMBLEMS = {
  // A golden shield with a cyan crystal.
  mlbb: (
    <>
      <path fill="#fbbf24" d="M24 3 6 9v14c0 11 8 18 18 22Z" />
      <path fill="#d97706" d="m24 3 18 6v14c0 11-8 18-18 22Z" />
      <path fill="#0b1e3a" d="M24 8 10.5 12.5V23c0 8.5 6 14 13.5 17.3C31.5 37 37.5 31.5 37.5 23V12.5Z" />
      <path fill="#cffafe" d="M20 15h8l-4 5.5Z" />
      <path fill="#67e8f9" d="m20 15-5 5.5h9Z" />
      <path fill="#22d3ee" d="m28 15 5 5.5h-9Z" />
      <path fill="#06b6d4" d="M15 20.5h9V34Z" />
      <path fill="#0e7490" d="M33 20.5h-9V34Z" />
    </>
  ),
  // A flame with a hot core.
  freefire: (
    <>
      <path fill="#f97316" d="M25 3c-4 5-5.5 11.5-5 19-2-1-3-2.5-4.5-5.5C13.5 20.5 10 24 10 30c0 9 6 15 14 15Z" />
      <path fill="#dc2626" d="M25 3c2 8 12 13 13 25 .6 10-6 17-14 17Z" />
      <path fill="#fbbf24" d="M24.5 20c-1.5 3-2 6-1.5 9.5-1-.5-1.5-1-2.5-2.5-1 3-3.5 4.5-3.5 8.5 0 4 3 7 7 7Z" />
      <path fill="#fb923c" d="M24.5 20c1.5 6 6.5 8 6.5 14.5 0 5-3 8-7 8Z" />
      <path fill="#fef3c7" d="M24 31c-2 2.5-3 4-3 6s1.3 3.5 3 3.5 3-1.5 3-3.5-1-3.5-3-6Z" />
    </>
  ),
  // A building block.
  roblox: (
    <>
      <path fill="#f87171" d="m24 4 18 10-18 10L6 14Z" />
      <path fill="#dc2626" d="m6 14 18 10v20L6 34Z" />
      <path fill="#991b1b" d="M42 14 24 24v20l18-10Z" />
      <path fill="#e2e8f0" d="m24 9 9 5-9 5-9-5Z" />
      <path fill="#64748b" d="m10.5 23 9 5v8.5l-9-5Z" />
      <path fill="#334155" d="m37.5 23-9 5v8.5l9-5Z" />
    </>
  ),
};

export default function GameEmblem({ slug, className }) {
  return (
    <svg viewBox="0 0 48 48" aria-hidden="true" className={className}>
      {EMBLEMS[slug]}
    </svg>
  );
}
