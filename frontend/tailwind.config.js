// The values are in src/index.css.
const themeColor = (name) => `hsl(var(--${name}) / <alpha-value>)`

/** @type {import('tailwindcss').Config} */
export default {
  // The components in src/components/ui have dark styles, but the app has none.
  // With "class" they stay off when a phone is in dark mode.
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
        border: themeColor('border'),
        input: themeColor('input'),
        ring: themeColor('ring'),
      },
    },
  },
  plugins: [],
}
