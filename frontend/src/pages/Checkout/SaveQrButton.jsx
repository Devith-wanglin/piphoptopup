import { DownloadIcon } from 'lucide-react';
import { useRef, useState } from 'react';
import { QRCodeSVG } from 'qrcode.react';
import { Button } from '@/components/ui/button';
import km from '../../locales/km';
import { drawQrImage, saveImage } from '../../utils/qrImage';

/**
 * Saves the KHQR as a picture, for customers who pay on the phone that shows it. They open it in their bank app.
 */
export default function SaveQrButton({ order, variant = 'cta' }) {
  const qrRef = useRef(null);
  // null, 'saved' or 'failed'.
  const [result, setResult] = useState(null);

  const handleSave = async () => {
    setResult(null);
    try {
      await saveImage(await drawQrImage(qrRef.current, order), `KHQR-${order.order_number}.png`);
      setResult('saved');
    } catch (error) {
      // The customer has closed the share menu.
      if (error.name !== 'AbortError') {
        setResult('failed');
      }
    }
  };

  return (
    <div>
      <QRCodeSVG ref={qrRef} value={order.payment.qr_string} level="M" marginSize={4} className="hidden" />
      <Button type="button" variant={variant} size="lg" onClick={handleSave} className="w-full px-4">
        <DownloadIcon aria-hidden="true" />
        {km.payment.saveImage}
      </Button>
      {/* No browser says whether a download has worked, and some browsers inside other apps silently ignore it. */}
      <p
        role="status"
        className={`text-center text-sm ${result ? 'mt-2' : ''} ${result === 'failed' ? 'text-destructive' : 'text-muted-foreground'}`}
      >
        {result === 'saved' && km.payment.imageSaved}
        {result === 'failed' && km.payment.imageFailed}
      </p>
    </div>
  );
}
