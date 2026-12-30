import { createApp, Fragment, h } from 'vue';
import { createInertiaApp, Link } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import FlashToast from './components/FlashToast.vue';
import FullscreenButton from './components/FullscreenButton.vue';
import PwaInstallPrompt from './components/PwaInstallPrompt.vue';

Link.props.prefetch.default = true;
Link.props.cacheFor.default = ['30s', '5m'];

const appName = import.meta.env.VITE_APP_NAME || 'Employee Portal';
const colorScheme = window.matchMedia('(prefers-color-scheme: dark)');

function syncColorScheme() {
    document.documentElement.classList.toggle('dark', colorScheme.matches);
}

syncColorScheme();
colorScheme.addEventListener('change', syncColorScheme);

createInertiaApp({
    title: (title) => (title ? `${title} · ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./pages/${name}.vue`,
            import.meta.glob('./pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        createApp({
            render: () => h(Fragment, [h(App, props), h(FlashToast)]),
        })
            .use(plugin)
            .mount(el);
        mountPwaInstallPrompt();
        mountFullscreenButton();
    },
    defaults: {
        prefetch: {
            cacheFor: ['30s', '5m'],
            hoverDelay: 50,
        },
    },
    progress: {
        color: '#053b63',
        delay: 400,
    },
});

function mountFullscreenButton() {
    if (document.getElementById('fullscreen-button-root')) {
        return;
    }

    const root = document.createElement('div');
    root.id = 'fullscreen-button-root';
    document.body.appendChild(root);
    createApp(FullscreenButton).mount(root);
}

function mountPwaInstallPrompt() {
    if (document.getElementById('pwa-install-root')) {
        return;
    }

    const root = document.createElement('div');
    root.id = 'pwa-install-root';
    document.body.appendChild(root);
    createApp(PwaInstallPrompt).mount(root);
}

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker
            .register('/sw.js', {
                scope: '/',
                updateViaCache: 'none',
            })
            .catch((error) => {
                console.error('Service worker registration failed.', error);
            });
    });
}
