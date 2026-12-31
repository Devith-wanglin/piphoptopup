import { formatKhr } from './format';
import { formatPlayer } from './playerId';
import { PAYMENT_BRANDS, isAbaPay } from './paymentMethods';
import { translate } from './translate';

const WIDTH = 720;
const HEIGHT = 1080;
const PADDING = 40;
const BAND_HEIGHT = 104;
const QR_TOP = 236;
const QR_SIZE = WIDTH - 2 * PADDING;

/** The KHQR as a picture for the gallery of the phone. It also says what is paid and for whom, like the page. */
export const drawQrImage = (qrSvg, order) => {
  const canvas = document.createElement('canvas');
  const context = canvas.getContext('2d');
  const { title, color } = PAYMENT_BRANDS[isAbaPay(order) ? 'aba_khqr' : 'bakong_khqr'];
  const { fontFamily } = getComputedStyle(document.body);
  const moduleCount = Number(qrSvg.getAttribute('viewBox').split(' ')[2]);
  const write = (text, y, size, weight, fill) => {
    context.font = `${weight} ${size}px ${fontFamily}`;
    context.fillStyle = fill;
    context.fillText(text, WIDTH / 2, y, WIDTH - 2 * PADDING);
  };

  canvas.width = WIDTH;
  canvas.height = HEIGHT;
  context.textAlign = 'center';
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, WIDTH, HEIGHT);
  context.fillStyle = color;
  context.fillRect(0, 0, WIDTH, BAND_HEIGHT);
  write(title, 72, 56, 800, '#ffffff');
  write(`$${order.amount_usd}`, 178, 60, 700, '#0f172a');
  write(formatKhr(order.amount_khr), 222, 30, 400, '#475569');

  // The picture on the page can come from the gateway, and a canvas with a picture of another site cannot be saved. So
  // the KHQR is drawn again from the shapes of our own one, which has the same text.
  context.save();
  context.translate(PADDING, QR_TOP);
  context.scale(QR_SIZE / moduleCount, QR_SIZE / moduleCount);
  qrSvg.querySelectorAll('path').forEach((path) => {
    context.fillStyle = path.getAttribute('fill');
    context.fill(new Path2D(path.getAttribute('d')));
  });
  context.restore();

  write(translate(order.package_name), 930, 38, 700, '#0f172a');
  write(
    formatPlayer({ name: order.player_name, playerId: order.player_id, zoneId: order.zone_id }),
    984,
    30,
    400,
    '#0f172a',
  );
  write(order.order_number, 1034, 26, 400, '#475569');

  return new Promise((resolve, reject) => {
    canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('The browser made no picture.'))), 'image/png');
  });
};

/**
 * Gives a picture to the phone. An iPhone puts downloads into "Files", where bank apps do not look, but its share menu
 * has "Save Image". Android is the other way round: downloads are in the gallery, and the share menu cannot save.
 */
export const saveImage = async (blob, name) => {
  const file = new File([blob], name, { type: blob.type });

  if (/iPhone|iPad|iPod/.test(navigator.userAgent) && navigator.canShare?.({ files: [file] })) {
    await navigator.share({ files: [file] });

    return;
  }

  const link = document.createElement('a');
  link.href = URL.createObjectURL(file);
  link.download = name;
  link.click();
  // The browser reads the file after the click.
  setTimeout(() => URL.revokeObjectURL(link.href), 60_000);
};
