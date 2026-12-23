import km from '../../locales/km';

const SUPPORT_URL = import.meta.env.VITE_SUPPORT_URL;

export default function SupportNote({ orderNumber }) {
  return (
    <p className="text-sm text-slate-600">
      {km.support.needHelp}{' '}
      {SUPPORT_URL ? (
        <a
          href={SUPPORT_URL}
          target="_blank"
          rel="noreferrer"
          className="font-semibold text-indigo-700 underline"
        >
          {km.support.contact}
        </a>
      ) : (
        km.support.contact
      )}{' '}
      {km.support.sendNumber} <strong className="whitespace-nowrap">{orderNumber}</strong>
    </p>
  );
}
