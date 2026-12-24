import { CheckIcon, HouseIcon, LockIcon, SettingsIcon, UserRoundIcon, XIcon } from 'lucide-react';
import km from '../../../locales/km';
import BlockFace from './BlockFace';

function Wordmark({ kind, className }) {
  return (
    <span className="flex flex-col items-center gap-1 text-white">
      <span className="text-xl font-black leading-none tracking-tight">ROBLOX</span>{' '}
      <span className={`rounded px-1.5 text-xs font-extrabold leading-5 tracking-widest ${className}`}>{kind}</span>
    </span>
  );
}

/** Lines instead of words, because only the look of the page matters here. */
function Line({ className }) {
  return <span className={`block h-1.5 rounded-full bg-white/25 ${className}`} />;
}

function UncheckedAccount() {
  return (
    <span className="flex w-full flex-col items-center gap-1.5 px-3">
      <span aria-hidden="true" className="flex w-full items-center gap-2 blur-[3px]">
        <BlockFace className="size-10 shrink-0 rounded-full" />
        <span className="flex-1 space-y-2">
          <Line className="w-4/5" />
          <Line className="w-1/2" />
        </span>
      </span>
      <span className="flex items-center gap-1 rounded-full bg-black/60 px-2.5 text-xs font-semibold">
        <LockIcon aria-hidden="true" className="size-3.5" />
        Unchecked
      </span>
    </span>
  );
}

function StandardAccount() {
  return (
    <span className="flex w-full flex-col gap-1.5 px-3">
      <span className="flex items-center gap-2">
        <BlockFace className="size-6 shrink-0 rounded-full ring-2 ring-emerald-400/70" />
        <span className="text-base font-black leading-none tracking-tight text-white">ROBLOX</span>
      </span>
      {[HouseIcon, UserRoundIcon, SettingsIcon].map((Icon, index) => (
        <span key={index} aria-hidden="true" className="flex items-center gap-2 text-white/70">
          <Icon className="size-3 shrink-0" />
          <Line className={['w-3/5', 'w-4/5', 'w-1/2'][index]} />
        </span>
      ))}
    </span>
  );
}

const KINDS = [
  {
    kind: 'kids',
    background: 'bg-gradient-to-br from-blue-600 to-blue-800',
    picture: <Wordmark kind="KIDS" className="bg-amber-300 text-blue-950" />,
  },
  {
    kind: 'select',
    background: 'bg-gradient-to-br from-violet-600 to-indigo-900',
    picture: <Wordmark kind="SELECT" className="bg-white text-violet-900" />,
  },
  { kind: 'unchecked', background: 'bg-slate-800', picture: <UncheckedAccount /> },
  { kind: 'standard', background: 'bg-slate-900', picture: <StandardAccount />, canBuy: true },
];

export default function AccountKinds() {
  return (
    <ul className="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
      {KINDS.map(({ kind, background, picture, canBuy }) => {
        const Icon = canBuy ? CheckIcon : XIcon;

        return (
          <li
            key={kind}
            className={`overflow-hidden rounded-xl border ${canBuy ? 'border-emerald-500/60' : 'border-white/10'}`}
          >
            <span className={`relative isolate grid h-24 place-items-center overflow-hidden ${background}`}>
              {picture}
            </span>
            <span
              className={`flex items-center justify-center gap-1 py-1 text-xs font-bold text-white ${canBuy ? 'bg-emerald-700' : 'bg-red-600'}`}
            >
              <Icon aria-hidden="true" className="size-3.5" strokeWidth={3} />
              {canBuy ? km.robloxAccount.canBuy : km.robloxAccount.cannotBuy}
            </span>
          </li>
        );
      })}
    </ul>
  );
}
