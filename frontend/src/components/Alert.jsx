const TONES = {
  error: 'border-red-200 bg-red-50 text-red-800',
  warning: 'border-amber-300 bg-amber-50 text-amber-900',
};

export default function Alert({ tone = 'error', children }) {
  return (
    <div role="alert" className={`space-y-3 rounded-xl border p-3 text-sm ${TONES[tone]}`}>
      {children}
    </div>
  );
}
