/** Static Tailwind build for FARE PAY (replaces the runtime cdn.tailwindcss.com). */
const sky = {
  50: '#f0f9ff', 100: '#e0f2fe', 200: '#bae6fd', 300: '#7dd3fc', 400: '#38bdf8',
  500: '#0ea5e9', 600: '#0284c7', 700: '#0369a1', 800: '#075985', 900: '#0c4a6e', 950: '#082f49',
};
module.exports = {
  content: [
    './router.php',
    './controllers/**/*.php',
    './views/**/*.php',
    './lib/**/*.php',
  ],
  safelist: [
    'bottom-[-18px]', 'left-0', 'left-[13px]', 'resize-y', 'ring-4', 'ring-white', 'top-7', 'w-px',
    { pattern: /^h-(6|8|10|12|14|16|20|24)$/ },
    { pattern: /^w-(6|8|10|12|14|16|20|24|auto)$/ },
  ],
  theme: {
    extend: {
      colors: {
        brand: sky,
        indigo: sky,
      },
      fontFamily: {
        sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'],
        fun: ['Fredoka', '"Plus Jakarta Sans"', 'sans-serif'],
      },
    },
  },
  plugins: [],
};
