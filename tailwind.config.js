/** @type {import('tailwindcss').Config} */
module.exports = {
  content: [
    "./*.php",
    "./*.html",
    "./yayasan2/*.php",
    "./includes/**/*.php",
    "./assets/js/*.js"
  ],
  theme: {
    extend: {
      fontFamily: {
        sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'],
        arabic: ['"Amiri"', 'serif'],
      },
      colors: {
        sadigs: {
          50: '#f0fdfa',
          100: '#ccfbf1',
          600: '#0b8478',
          700: '#0f766e',
          800: '#115e59',
          900: '#134e4a',
        }
      }
    }
  },
  plugins: [],
}
