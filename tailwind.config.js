/** @type {import('tailwindcss').Config} */
module.exports = {
    content: [
        './assets/controllers/**/*.js',
        './assets/dashboard/**/*.js',
        './templates/**/*.html.twig',
    ],
    darkMode: 'class',
    theme: {
        extend: {
            fontFamily: {
                sans: ['Inter', 'sans-serif'],
                mono: ['JetBrains Mono', 'monospace'],
            },
            colors: {
                tv: {
                    bg: '#0B0E14',
                    panel: '#131722',
                    hover: '#1E222D',
                    border: '#2A2E39',
                    text: '#D1D4DC',
                    muted: '#787B86',
                    blue: '#2962FF',
                    green: '#089981',
                    red: '#F23645',
                    amber: '#F59E0B',
                    purple: '#9C27B0'
                }
            }
        }
    },
};
