import { useState } from 'react';
import { QRCodeSVG } from 'qrcode.react';

export default function PaymentQr({ payment }) {
  const [hasImageFailed, setHasImageFailed] = useState(false);

  return (
    <div className="mx-auto w-64 rounded-2xl border border-slate-200 bg-white p-3">
      {payment.qr_image_url && !hasImageFailed ? (
        <img
          src={payment.qr_image_url}
          alt="Payment QR"
          onError={() => setHasImageFailed(true)}
          className="h-auto w-full"
        />
      ) : (
        <QRCodeSVG value={payment.qr_string} title="Payment QR" level="M" marginSize={2} className="h-auto w-full" />
      )}
    </div>
  );
}
