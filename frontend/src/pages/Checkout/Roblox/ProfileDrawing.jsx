import { CheckIcon, EllipsisIcon, XIcon } from 'lucide-react';
import { cn } from '@/lib/utils';
import km from '../../../locales/km';
import BlockFace from './BlockFace';

/**
 * A profile in the Roblox app, drawn and not photographed. With `hasLabels` it says which of the two names we need.
 */
export default function ProfileDrawing({ hasLabels = false }) {
  return (
    <div
      role="img"
      aria-label={km.robloxAccount.drawing}
      className="mx-auto w-full max-w-72 overflow-hidden rounded-3xl border border-white/15 bg-[#16171d] shadow-xl"
    >
      <div className="flex items-center justify-between bg-black/40 px-4 py-2 text-white">
        <span className="text-sm font-black tracking-tight">ROBLOX</span>
        <EllipsisIcon className="size-4" />
      </div>
      <div className="flex flex-col items-center gap-3 px-4 py-5 text-center">
        <BlockFace className="size-20 rounded-full ring-4 ring-white/10" />
        <div className="space-y-2">
          <div>
            <p className="text-xl font-bold leading-tight text-white">CoolKid</p>
            {hasLabels && (
              <p className="flex items-center justify-center gap-1 text-xs font-medium text-red-300">
                <XIcon className="size-3.5" strokeWidth={3} />
                {km.robloxAccount.notThisName}
              </p>
            )}
          </div>
          <div>
            <p
              className={cn(
                'mx-auto w-fit text-slate-300',
                hasLabels && 'rounded-lg px-2 font-semibold text-white ring-2 ring-amber-400',
              )}
            >
              @CoolKid123
            </p>
            {hasLabels && (
              <p className="mt-1 flex items-center justify-center gap-1 text-xs font-medium text-emerald-300">
                <CheckIcon className="size-3.5" strokeWidth={3} />
                {km.robloxAccount.thisName}
              </p>
            )}
          </div>
        </div>
        <div className="flex w-full justify-center gap-6">
          {['w-10', 'w-12', 'w-10'].map((width, index) => (
            <span key={index} className="flex flex-col items-center gap-1.5">
              <span className="h-2 w-6 rounded-full bg-white/50" />
              <span className={`h-1.5 rounded-full bg-white/20 ${width}`} />
            </span>
          ))}
        </div>
      </div>
    </div>
  );
}
