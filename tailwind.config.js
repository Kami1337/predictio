/** @type {import('tailwindcss').Config} */
module.exports = {
  content: [
    './assets/**/*.js',
    './templates/**/*.twig',
    './src/**/*.php'
  ],
  theme: {
    extend: {
      colors: {
        // Traveller brand colors
        'brand': {
          primary: '#0A3334',      // Dark teal
          secondary: '#10494A',     // Medium teal
          accent: '#2D7A7B',       // Accent teal
          light: '#E8F3F3',        // Very light teal
          dark: '#051819',         // Darker teal for depth
        }
      },
      backgroundImage: {
        'gradient-radial': 'radial-gradient(var(--tw-gradient-stops))',
        'gradient-brand': 'linear-gradient(135deg, #0A3334 0%, #2D7A7B 100%)',
        'gradient-brand-subtle': 'linear-gradient(135deg, #E8F3F3 0%, #ffffff 50%, #E8F3F3 100%)',
        'gradient-mesh': 'radial-gradient(at 0% 0%, rgba(10, 51, 52, 0.1) 0px, transparent 50%), radial-gradient(at 100% 100%, rgba(45, 122, 123, 0.1) 0px, transparent 50%)',
      },
      boxShadow: {
        'glow': '0 0 20px rgba(10, 51, 52, 0.3)',
        'glow-lg': '0 0 40px rgba(45, 122, 123, 0.4)',
        'glass': '0 8px 32px 0 rgba(10, 51, 52, 0.1)',
        'inner-glow': 'inset 0 0 20px rgba(45, 122, 123, 0.1)',
      },
      backdropBlur: {
        'xs': '2px',
      }
    }
  },
  plugins: [],
  safelist: [
    'text-gray-900',
    'bg-gray-50',
    'bg-white',
  ]
};
