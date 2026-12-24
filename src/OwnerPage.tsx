import { PageContentBlock } from '@pterodactyl/sdk';
import { Owner } from './api';
import { Alerts } from './Alerts';
import { useWords } from './words';

export default function OwnerPage() {
    const { t } = useWords();
    return (
        <Owner value={true}>
            <PageContentBlock title={t('title')}>
                <Alerts manages />
            </PageContentBlock>
        </Owner>
    );
}
