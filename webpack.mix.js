const mix = require('laravel-mix');
const path = require('path');
const webpack = require('webpack'); // Add this

// Your existing mix.js, mix.sass, mix.alias code here...

mix.js('resources/js/backend-bundle.js', 'public/js/backend-bundle.min.js')
    .sass('resources/scss/backend-bundle.scss', 'public/css/backend-bundle.min.css')
    .sass('public/scss/backend.scss', 'public/css')
    .options({
        processCssUrls: false
    });

mix.alias({
    '@': path.join(__dirname, 'resources/js')
});

mix.js('resources/js/app.js', 'public/js/landing-app.min.js').vue()
    .sass('resources/scss/handyman.scss', 'public/css/landing-page.min.css')
    .sass('resources/scss/rtl.scss', 'public/css/landing-page-rtl.min.css')
    .sass('resources/scss/custom.scss', 'public/css/landing-page-custom.min.css');

// Add this to define Vue feature flag for production build:
mix.webpackConfig({
    plugins: [
        new webpack.DefinePlugin({
            __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false',
        }),
    ],
});
