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
