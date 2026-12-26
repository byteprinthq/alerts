import './styles.css';
import Banner from './Banner';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens, slots }) {
        // Above the console while something is wrong.
        slots.register('server.console.before', Banner);
        screens.register('main', () => import('./Page'), { visible: ({ server }) => useOpen('alerts', server) });
        screens.register('owner', () => import('./OwnerPage'));
    },
});
