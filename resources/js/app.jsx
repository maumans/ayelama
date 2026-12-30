import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import SessionExpiree from '@/Components/SessionExpiree';
import { surveillerSession } from '@/lib/sessionExpiree';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        surveillerSession(props.initialPage);

        root.render(
            <>
                <App {...props} />
                <SessionExpiree />
            </>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});
