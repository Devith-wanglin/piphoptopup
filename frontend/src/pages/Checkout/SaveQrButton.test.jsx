import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import km from '../../locales/km';
import SaveQrButton from './SaveQrButton';

const ORDER = {
  order_number: 'TKH-20250101-0001',
  package_name: '56 Diamonds',
  player_id: '123456789',
  zone_id: '1234',
  player_name: 'Player6789',
  amount_usd: '0.99',
  amount_khr: 4000,
  // The page shows the picture of the gateway, which a canvas could not save.
  payment: { method: 'anajakpay', qr_string: 'MOCK-KHQR', qr_image_url: 'https://gateway.test/qr.png' },
};
const FILE_NAME = 'KHQR-TKH-20250101-0001.png';

let context;
let downloads;
let share;

const save = async () => {
  render(<SaveQrButton order={ORDER} />);
  await userEvent.click(screen.getByRole('button', { name: km.payment.saveImage }));

  return screen.getByRole('status').textContent;
};

const pretendIphone = () => {
  vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)');
  Object.assign(navigator, { canShare: () => true, share });
};

// jsdom cannot draw. This checks what goes into the picture, and a browser has to show how it looks.
beforeEach(() => {
  context = { fillRect: vi.fn(), fillText: vi.fn(), fill: vi.fn(), save() {}, restore() {}, translate() {}, scale: vi.fn() };
  downloads = [];
  share = vi.fn().mockResolvedValue();
  vi.stubGlobal('Path2D', class {
    constructor(shape) {
      this.shape = shape;
    }
  });
  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context);
  vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((give) => give(new Blob(['png'], { type: 'image/png' })));
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function click() {
    downloads.push([this.download, this.href]);
  });
  URL.createObjectURL = () => 'blob:khqr';
});

afterEach(() => {
  delete navigator.canShare;
  delete navigator.share;
  delete URL.createObjectURL;
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

it('downloads the KHQR with the price, the package and the player', async () => {
  expect(await save()).toBe(km.payment.imageSaved);

  expect(downloads).toEqual([[FILE_NAME, 'blob:khqr']]);
  expect(context.fillText.mock.calls.map(([text]) => text)).toEqual([
    'KHQR',
    '$0.99',
    '4,000៛',
    'ពេជ្រ 56 គ្រាប់',
    'Player6789 - 123456789 (1234)',
    'TKH-20250101-0001',
  ]);
  // The white ground and the black modules.
  expect(context.fill.mock.calls.every(([{ shape }]) => shape.length > 0)).toBe(true);
  expect(context.fill).toHaveBeenCalledTimes(2);
  expect(context.scale.mock.calls[0][0]).toBeGreaterThan(1);
});

it('opens the share menu on an iPhone, which has "Save Image"', async () => {
  pretendIphone();

  expect(await save()).toBe(km.payment.imageSaved);
  expect(share.mock.calls[0][0].files[0].name).toBe(FILE_NAME);
  expect(downloads).toEqual([]);
});

it('says nothing when the customer closes the share menu', async () => {
  pretendIphone();
  share.mockRejectedValue(new DOMException('Share canceled', 'AbortError'));

  expect(await save()).toBe('');
});

it('tells the customer to take a screenshot when the browser cannot make the picture', async () => {
  HTMLCanvasElement.prototype.toBlob.mockImplementation((give) => give(null));

  expect(await save()).toBe(km.payment.imageFailed);
});
