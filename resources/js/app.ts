import { createInertiaApp } from '@inertiajs/vue3';
import { createApp, h } from 'vue';
// @esoul-addon design-system
import '../css/app.css';
// @esoul-addon-end design-system
// @esoul-slot app-imports

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// @esoul-slot app-bootstrap

createInertiaApp({
    title: (title) => (title ? `${title} | ${appName}` : appName),
    pages: './pages',
    progress: {
        color: '#4B5563',
    },
    setup({ el, App, props, plugin }) {
        const app = createApp({ render: () => h(App, props) }).use(plugin);
        // @esoul-slot vue-plugins
        if (el) {
            app.mount(el);
        }
    },
});
