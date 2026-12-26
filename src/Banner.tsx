import { useCurrentServerRequired } from '@pterodactyl/sdk';
import { useSaid } from './plans';
import { ago, list, useWords } from './words';

interface Open {
    kind: string;
    since: number | null;
}

/** Above the console while an alert of this server is open. The panel says it along with the server, so nothing is asked. */
export default function Banner() {
    const { uuid } = useCurrentServerRequired().attributes;
    const said = useSaid<{ open: Open[] }>('alerts', uuid);
    return said?.open?.length ? <Shown open={said.open} /> : null;
}

function Shown({ open }: { open: Open[] }) {
    const { t, locale, dir, waits } = useWords();
    if (waits) return null;
    const first = Math.min(...open.map((one) => one.since ?? Infinity));
    return (
        <div dir={dir} role='status' className='alertx-banner'>
            <span aria-hidden className='alertx-dot alertx-dot-bad' />
            <p>
                <strong>{t('banner.open', { what: list(open.map((one) => t(`name.${one.kind}`)), locale) })}</strong>
                {Number.isFinite(first) && <span> {t('banner.since', { when: ago(new Date(first * 1000).toISOString(), locale) })}</span>}
            </p>
        </div>
    );
}
