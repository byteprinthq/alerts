import { ServerContentBlock, useServerPermission } from '@pterodactyl/sdk';
import { Alerts } from './Alerts';
import { useWords } from './words';

export default function Page() {
    const { t } = useWords();
    const manages = useServerPermission('ext.alerts.manage');
    return (
        <ServerContentBlock title={t('title')}>
            <Alerts manages={manages} />
        </ServerContentBlock>
    );
}
