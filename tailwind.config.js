import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
    ],

    // Status classes are built from data (e.g. "status-{{ state }}").
    safelist: [
        'status-normal', 'status-online', 'status-alarm', 'status-sensor_fault',
        'status-offline', 'status-unknown', 'status-disabled',
        'status-last-normal', 'status-last-alarm', 'status-last-sensor_fault',
    ],

    theme: {
        extend: {
            // RS Azra brand palette, taken from rsazra.co.id (500 is the logo wordmark teal; 50-700 are the
            // site's own "primary" scale; 800-950 are darker steps of it).
            colors: {
                azra: {
                    50: '#e6f3f3',
                    100: '#cce7e6',
                    200: '#99cfcd',
                    300: '#66b7b5',
                    400: '#339f9c',
                    500: '#007774',
                    600: '#006e6b',
                    700: '#005654',
                    800: '#00403f',
                    900: '#002b2a',
                    950: '#001a19',
                    green: '#82be42', // cross in the RS Azra logo
                },
            },
            fontFamily: {
                sans: ['"IBM Plex Sans"', ...defaultTheme.fontFamily.sans],
                mono: ['"IBM Plex Mono"', ...defaultTheme.fontFamily.mono],
            },
        },
    },

    plugins: [forms],
};
