import { useEffect, useRef } from 'react';
import { MOTION_QUERY } from '@/lib/motion';
import useMediaQuery from '../../hooks/useMediaQuery';

const START_AFTER_MS = 1_000;

/**
 * The night sky behind the storefront. The glow and the grid never move, so the browser draws them only once.
 * The lights on the canvas are a decoration: they are downloaded after the checkout is there, not at all for customers
 * who turned animations off, and nothing is missing when the download fails.
 */
export default function AmbientBackground() {
  const canvasRef = useRef(null);
  const isMotionAllowed = useMediaQuery(MOTION_QUERY);

  useEffect(() => {
    if (!isMotionAllowed) {
      return undefined;
    }
    let isCurrent = true;
    let stop = null;
    const timer = setTimeout(async () => {
      const particles = await import('../../utils/particles').catch(() => null);

      if (isCurrent) {
        stop = particles?.startParticles(canvasRef.current);
      }
    }, START_AFTER_MS);

    return () => {
      isCurrent = false;
      clearTimeout(timer);
      stop?.();
    };
  }, [isMotionAllowed]);

  return (
    <div
      aria-hidden="true"
      className="pointer-events-none fixed inset-0 -z-10 bg-gradient-to-b from-[#08090D] to-[#0E1118]"
    >
      <div className="absolute inset-0 bg-[radial-gradient(48rem_26rem_at_50%_-6rem,rgb(99_102_241/0.28),transparent),radial-gradient(36rem_30rem_at_100%_100%,rgb(139_92_246/0.14),transparent)]" />
      <div className="absolute inset-0 bg-[linear-gradient(rgb(255_255_255/0.035)_1px,transparent_1px),linear-gradient(90deg,rgb(255_255_255/0.035)_1px,transparent_1px)] bg-[size:3rem_3rem] [mask-image:radial-gradient(60rem_36rem_at_50%_0,black,transparent)]" />
      {isMotionAllowed && <canvas ref={canvasRef} className="h-full w-full" />}
    </div>
  );
}
