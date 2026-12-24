import { render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MOTION_QUERY } from '@/lib/motion';
import AmbientBackground from './AmbientBackground';

let context;

const allowMotion = (isAllowed) =>
  vi.stubGlobal('matchMedia', (query) => ({
    matches: isAllowed && query === MOTION_QUERY,
    addEventListener() {},
    removeEventListener() {},
  }));

const wait = async (milliseconds) => {
  await vi.advanceTimersByTimeAsync(milliseconds);
  await vi.dynamicImportSettled();
};

/** How often the lights are drawn in one second. */
const countDrawings = async () => {
  context.clearRect.mockClear();
  await wait(1_000);

  return context.clearRect.mock.calls.length;
};

const setHidden = (isHidden) => {
  vi.spyOn(document, 'hidden', 'get').mockReturnValue(isHidden);
  document.dispatchEvent(new Event('visibilitychange'));
};

beforeEach(() => {
  vi.useFakeTimers();
  // jsdom has no canvas.
  context = { scale() {}, clearRect: vi.fn(), beginPath() {}, arc: vi.fn(), fill() {} };
  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context);
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('background of the storefront', () => {
  it('starts after the checkout, rests in a hidden tab and ends with the page', async () => {
    allowMotion(true);
    const { container, unmount } = render(<AmbientBackground />);
    await wait(900);
    expect(context.clearRect).not.toHaveBeenCalled();

    await wait(200);
    expect(await countDrawings()).toBeGreaterThan(10);
    // Nothing for screen readers, and nothing that catches a tap.
    expect(container.firstChild.getAttribute('aria-hidden')).toBe('true');
    expect(container.firstChild.className).toContain('pointer-events-none');

    setHidden(true);
    expect(await countDrawings()).toBe(0);
    setHidden(false);
    expect(await countDrawings()).toBeGreaterThan(10);

    unmount();
    expect(await countDrawings()).toBe(0);
  });

  it('is a still picture for customers who turned animations off', async () => {
    allowMotion(false);
    const { container } = render(<AmbientBackground />);
    await wait(5_000);

    expect(container.querySelector('canvas')).toBeNull();
    expect(HTMLCanvasElement.prototype.getContext).not.toHaveBeenCalled();
  });

  it('does not disturb the checkout in a browser without a canvas', async () => {
    allowMotion(true);
    HTMLCanvasElement.prototype.getContext.mockReturnValue(null);
    const { unmount } = render(<AmbientBackground />);
    await wait(2_000);

    expect(HTMLCanvasElement.prototype.getContext).toHaveBeenCalled();
    expect(unmount).not.toThrow();
  });
});
