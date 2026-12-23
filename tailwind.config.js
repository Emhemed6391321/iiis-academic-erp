/** @type {import('tailwindcss').Config} */
module.exports = {
  // the same theme the in-browser compiler uses: colours and font follow «المظهر والخطوط»
  ...require('./public/js/tailwind-theme.js'),
  content: [
    "./resources/**/*.blade.php",
    "./resources/**/*.js",
    "./resources/**/*.vue",
    "./public/**/*.js",
    "./public/**/*.html",
  ],
  plugins: [],
}
