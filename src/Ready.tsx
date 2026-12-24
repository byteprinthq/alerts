import { Button } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { AGAIN, useApi, useOwner, usual, type All } from './api';
import { usePhrases } from './phrases';
import { Picks, Wrong } from './ui';
import { useWords } from './words';

const sets: Record<string, string[]> = {
    trouble: ['crash', 'offline', 'backup_failed', 'install_failed'],
    full: ['memory', 'disk'],
    guard: ['helper_added', 'helper_removed', 'files_deleted', 'backup_deleted', 'database_password', 'password'],
    open: ['start', 'stop'],
    nodes: ['node'],
};

/** Several alerts with one press. What is there already is left out. */
export function Ready({ all }: { all: All }) {
    const { t } = useWords();
    const api = useApi();
    const owner = useOwner();
    const say = usePhrases();
    const queries = useQueryClient();
    const good = all.places.filter((place) => place.stops === null || place.stops === 'paused');
    const [picked, setPicked] = useState<number[]>(() => good.slice(0, 1).map((place) => place.id));
    const missing = (kinds: string[]) => kinds.filter((kind) => all.kinds.includes(kind) && (kind !== 'memory' || all.knows.memory) && (kind !== 'disk' || all.knows.disk) && !all.rules.some((rule) => rule.kind === kind && picked.every((id) => rule.places.includes(id))));
    const take = useMutation({
        mutationFn: (kinds: string[]) => api.post('/rules', { rules: kinds.map((kind) => ({ kind, options: usual(kind), again: AGAIN.includes(kind), urgent: false, places: picked })) }),
        onSuccess: () => {
            void queries.invalidateQueries({ queryKey: api.key('all') });
        },
    });
    const shown = Object.entries(sets).filter(([name, kinds]) => (name === 'nodes' ? owner : true) && kinds.some((kind) => all.kinds.includes(kind)));
    return (
        <div className='alertx-form'>
            {good.length > 1 && <Picks label={t('form.who')} picked={picked} options={good.map((place) => ({ value: place.id, label: say.place(place) }))} onPick={(id) => setPicked(picked.includes(id) ? picked.filter((one) => one !== id) : [...picked, id])} />}
            <ul className='alertx-ready'>
                {shown.map(([name, kinds]) => {
                    const left = missing(kinds);
                    return (
                        <li key={name}>
                            <h3>{t(`set.${name}`)}</h3>
                            <p className='alertx-quiet'>{t(`set.${name}_about`)}</p>
                            <div className='alertx-acts'>
                                {left.length ? (
                                    <Button size='small' isSecondary color='grey' disabled={!picked.length || take.isPending} isLoading={take.isPending && take.variables === left} onClick={() => take.mutate(left)}>
                                        {t('set.take')}
                                    </Button>
                                ) : (
                                    <p role='status' className='alertx-quiet'>{t('set.has')}</p>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ul>
            <Wrong error={take.error} />
        </div>
    );
}
