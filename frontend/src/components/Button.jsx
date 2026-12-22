import Spinner from './Spinner';

const VARIANTS = {
  primary: 'bg-indigo-600 text-white hover:bg-indigo-700',
  secondary: 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50',
};

const SIZES = {
  large: 'min-h-12 w-full px-4 py-2.5',
  small: 'min-h-10 px-4 py-2 text-sm',
};

export default function Button({
  variant = 'primary',
  size = 'large',
  type = 'button',
  isLoading = false,
  disabled = false,
  onClick,
  children,
}) {
  return (
    <button
      type={type}
      disabled={disabled || isLoading}
      onClick={onClick}
      className={`flex items-center justify-center gap-2 rounded-xl font-semibold transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 disabled:pointer-events-none disabled:opacity-50 ${SIZES[size]} ${VARIANTS[variant]}`}
    >
      {isLoading && <Spinner />}
      {children}
    </button>
  );
}
