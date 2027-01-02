import { useState } from 'react';
import { QRCodeSVG } from 'qrcode.react';
import Price from '../../components/Price';
import km from '../../locales/km';
import { isAbaPay, PAYMENT_BRANDS } from '../../utils/paymentMethods';

/**
 * The KHQR in a white frame like in the bank apps. The QR stays black on white with an empty edge of four modules, and
 * nothing moves or lies over it, so that every camera can read it.
 */
export default function PaymentQr({ order }) {
  const { payment } = order;
  const { title, className } = PAYMENT_BRANDS[isAbaPay(order) ? 'aba_khqr' : 'bakong_khqr'];
  const [hasImageFailed, setHasImageFailed] = useState(false);

  return (
    <div className="overflow-hidden rounded-2xl bg-white text-center text-slate-900">
      <p aria-hidden="true" className={`py-1 text-xl font-extrabold tracking-widest text-white md:py-2 ${className}`}>
        {title}
      </p>
      <Price usd={order.amount_usd} khr={order.amount_khr} className="flex items-baseline justify-center gap-2 py-1" />
      <div className="border-t border-dashed border-slate-300 p-3">
        {payment.qr_image_url && !hasImageFailed ? (
          <img
            src={payment.qr_image_url}
            alt={km.payment.qr}
            width="280"
            height="280"
            onError={() => setHasImageFailed(true)}
            className="aspect-square h-auto w-full object-contain"
          />
        ) : (
          <QRCodeSVG
            value={payment.qr_string}
            title={km.payment.qr}
            level="M"
            marginSize={4}
            className="h-auto w-full"
          />
        )}
      </div>
    </div>
  );
}
