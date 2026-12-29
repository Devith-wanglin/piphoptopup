// The values are in src/index.css.
const themeColor = (name) => `hsl(var(--${name}) / <alpha-value>)`

/** @type {import('tailwindcss').Config} */
export default {
  // Only the storefront is dark, because only its outer element has the class "dark" (CheckoutPage.jsx, MyOrdersPage.jsx).
  // With "class" the admin panel stays light when a phone is in dark mode.
  darkMode: 'class',
  content: ['./index.html', './src/**/*.{js,jsx}'],
  theme: {
    extend: {
      // The production CSP blocks fonts from other sites, so these are fonts that phones and computers already have.
      // Latin letters use the first ones. Khmer letters use the Khmer font of Android, Apple or Windows.
      fontFamily: {
        sans: ['system-ui', '-apple-system', '"Segoe UI"', 'Roboto', '"Noto Sans Khmer"', '"Khmer Sangam MN"', '"Leelawadee UI"', '"Khmer UI"', 'sans-serif'],
      },
      // Khmer letters have parts above and below the line, so the lines need more room than in Tailwind.
      fontSize: {
        xs: ['0.8125rem', '1.375rem'],
        sm: ['0.875rem', '1.5rem'],
        base: ['1rem', '1.75rem'],
        lg: ['1.125rem', '2rem'],
        xl: ['1.25rem', '2.125rem'],
        '2xl': ['1.5rem', '2.5rem'],
      },
      colors: {
        background: themeColor('background'),
        foreground: themeColor('foreground'),
        card: { DEFAULT: themeColor('card'), foreground: themeColor('card-foreground') },
        primary: { DEFAULT: themeColor('primary'), foreground: themeColor('primary-foreground') },
        secondary: { DEFAULT: themeColor('secondary'), foreground: themeColor('secondary-foreground') },
        muted: { DEFAULT: themeColor('muted'), foreground: themeColor('muted-foreground') },
        accent: { DEFAULT: themeColor('accent'), foreground: themeColor('accent-foreground') },
        destructive: { DEFAULT: themeColor('destructive'), foreground: themeColor('destructive-foreground') },
        success: themeColor('success'),
        warning: themeColor('warning'),
        border: themeColor('border'),
        input: themeColor('input'),
        ring: themeColor('ring'),
      },
      // A spring that goes a little too far and swings back. `String(spring(0.3, 0.3))` of Motion prints these numbers.
      // Older phones do not know linear() and use the normal curve of Tailwind.
      transitionTimingFunction: {
        spring:
          'linear(0, 0.1144, 0.3475, 0.5885, 0.7844, 0.9194, 0.9987, 1.0359, 1.046, 1.0413, 1.0308, 1.0196, 1.0104, 1.004, 1.0002, 0.9984, 1)',
      },
      // Only `transform` and `opacity` change, because a phone can move those without drawing the page again.
      keyframes: {
        rise: { from: { opacity: '0', transform: 'translateY(0.75rem)' } },
        pop: { from: { opacity: '0', transform: 'scale(0.5)' } },
        'slide-in': { from: { transform: 'translateX(-100%)' } },
        sheen: { from: { transform: 'translateX(-100%)' }, '35%, to': { transform: 'translateX(100%)' } },
        burst: {
          from: { opacity: '1', transform: 'scale(0.4)' },
          to: { opacity: '0', transform: 'translate(var(--burst-x), var(--burst-y)) rotate(var(--burst-turn))' },
        },
      },
      animation: {
        rise: 'rise 0.4s ease-out both',
        pop: 'pop 0.5s cubic-bezier(0.34, 1.56, 0.64, 1) both',
        'slide-in': 'slide-in 0.2s ease-out',
        sheen: 'sheen 4.5s ease-in-out infinite',
        burst: 'burst 1.1s cubic-bezier(0.16, 1, 0.3, 1) both',
      },
    },
  },
  plugins: [
    // `mouse:hover:` leaves out touch screens, where a card would keep its hover look after a tap.
    ({ addVariant }) => addVariant('mouse', '@media (hover: hover) and (pointer: fine)'),
  ],
}
