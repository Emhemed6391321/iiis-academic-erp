/*
 * The one Tailwind theme of the system, read by the in-browser compiler (dashboard, login) and by tailwind.config.js (public/css/app.css).
 * Colours are CSS variables written by partials/appearance.blade.php; the numbers beside them are the default look and are what a
 * page without that partial shows (official print frames).
 */
(function () {
    function v(name, fallback) { return 'rgb(var(--' + name + ', ' + fallback + ') / <alpha-value>)'; }
    function scale(name, values) {
        var out = {};
        [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950].forEach(function (step, i) { out[step] = v(name + '-' + step, values[i]); });
        return out;
    }
    var theme = {
        darkMode: 'class',
        theme: {
            extend: {
                fontFamily: {
                    sans: ['var(--app-font-family, "IBM Plex Sans Arabic")', 'Tahoma', 'Arial', 'sans-serif'],
                    // numbers and codes use the system font too; partials/appearance gives their digits one width
                    mono: ['var(--app-font-family, "IBM Plex Sans Arabic")', 'Tahoma', 'Arial', 'sans-serif']
                },
                colors: {
                    primary: { DEFAULT: v('primary-rgb', '43 120 165'), dark: v('primary-dark-rgb', '20 38 141'), soft: v('primary-soft-rgb', '240 247 251'), hover: v('primary-hover-rgb', '15 29 107'), deep: v('shade-700', '36 101 141') },
                    // the blues of the screens follow the system colours too; with the default look they are Tailwind's own values
                    blue: scale('shade', ['239 246 255', '219 234 254', '191 219 254', '147 197 253', '96 165 250', '59 130 246', '37 99 235', '29 78 216', '30 64 175', '30 58 138', '23 37 84']),
                    sky: scale('shade', ['240 249 255', '224 242 254', '186 230 253', '125 211 252', '56 189 248', '14 165 233', '2 132 199', '3 105 161', '7 89 133', '12 74 110', '8 47 73']),
                    indigo: scale('shade-d', ['238 242 255', '224 231 255', '199 210 254', '165 180 252', '129 140 248', '99 102 241', '79 70 229', '67 56 202', '55 48 163', '49 46 129', '30 27 75'])
                },
                borderRadius: { 'main': '20px', 'sm-custom': '12px' },
                boxShadow: {
                    'soft': '0 12px 24px rgba(15, 23, 42, 0.06)',
                    'hover': '0 18px 32px rgba(15, 23, 42, 0.10)',
                    'glow': '0 0 35px -5px rgb(var(--primary-rgb, 43 120 165) / 0.25)',
                    'glow-lg': '0 0 50px -10px rgb(var(--primary-dark-rgb, 20 38 141) / 0.35)',
                    'card': '0 20px 40px -15px rgba(15, 23, 42, 0.08), 0 0 0 1px rgba(226, 232, 240, 0.8)',
                    'sticky-rtl': '-6px 0 16px -4px rgba(0, 0, 0, 0.08)',
                    'bottom-sheet': '0 -10px 25px -5px rgba(0, 0, 0, 0.2)'
                }
            }
        }
    };
    if (typeof module !== 'undefined' && module.exports) { module.exports = theme; } else if (window.tailwind) { window.tailwind.config = theme; }
})();
