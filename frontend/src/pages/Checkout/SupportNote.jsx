const SUPPORT_URL = import.meta.env.VITE_SUPPORT_URL;

export default function SupportNote({ orderNumber }) {
  return (
    <p className="text-sm text-slate-600">
      Need help?{' '}
      {SUPPORT_URL ? (
        <a
          href={SUPPORT_URL}
          target="_blank"
          rel="noreferrer"
          className="font-semibold text-indigo-700 underline"
        >
          Contact support
        </a>
      ) : (
        'Contact support'
      )}{' '}
      and send this order number: <strong className="whitespace-nowrap">{orderNumber}</strong>
    </p>
  );
}
