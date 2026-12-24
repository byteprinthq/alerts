import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', () => import('./Page'), { visible: ({ server }) => useOpen('alerts', server) });
        screens.register('owner', () => import('./OwnerPage'));
    },
});
