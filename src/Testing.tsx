import { Button } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useApi, type Place, type Post } from './api';
import { Box, Dot, Wrong } from './ui';
import { apart, useWords } from './words';

/** Sends a test and says in plain words what the other side answered. */
export function Testing({ place, manages, onEdit, onClose }: { place: Place; manages: boolean; onEdit: (place: Place) => void; onClose: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const queries = useQueryClient();
    const [since, setSince] = useState(0);
    const [slow, setSlow] = useState(false);
    const send = useMutation({ mutationFn: () => (setSince(Date.now()), setSlow(false), api.post<Post>(`/places/${place.id}/test`)) });
    const begun = useRef(false);
    useEffect(() => {
        // Once, also when React mounts twice.
        if (!begun.current) send.mutate();
        begun.current = true;
    }, []);
    const id = send.data?.id;
    const post = useQuery({
        queryKey: api.key('post', id ?? 0),
        queryFn: () => api.get<Post>(`/posts/${id}`),
        enabled: !!id,
        refetchInterval: (query) => (['sent', 'failed', 'dropped'].includes(query.state.data?.state ?? '') ? false : 1500),
    }).data;
    const over = !!post && ['sent', 'failed', 'dropped'].includes(post.state);
    useEffect(() => {
        if (over) void queries.invalidateQueries({ queryKey: api.key('all') });
        const timer = over || !since ? undefined : setTimeout(() => setSlow(true), 20_000);
        return () => clearTimeout(timer);
    }, [over, since]);
    return (
        <Box open onClose={onClose} title={t('testing.title', { name: apart(place.name ?? '') })}>
            <div className='alertx-form'>
                {!send.error && (
                    <div className='alertx-answer' role='status'>
                        <Dot tone={!over ? 'busy' : post.state === 'sent' ? 'good' : 'bad'} />
                        <div key={over ? post.state : slow ? 'slow' : 'way'} className='alertx-in'>
                            <p className='alertx-sentence'>
                                {!over ? t(slow ? 'testing.slow' : 'testing.waiting') : post.state === 'sent' ? (place.kind === 'mail' ? t('testing.sent_mail') : place.bot ? t('testing.sent_bot') : t('testing.sent')) : t('testing.failed')}
                            </p>
                            {over && post.state !== 'sent' && post.note && (
                                <p className='alertx-quiet'>
                                    {t(`note.${post.note}`)}
                                </p>
                            )}
                            {over && post.code && (
                                <details className='alertx-details'>
                                    <summary>{t('testing.details')}</summary>
                                    <p className='alertx-quiet'>{t('testing.answer', { host: apart(place.host ?? ''), code: post.code })}</p>
                                </details>
                            )}
                        </div>
                    </div>
                )}
                <Wrong error={send.error} />
                <div className='alertx-ends'>
                    {over && post.state === 'failed' && manages && place.kind !== 'mail' && !place.bot && (
                        <Button isSecondary color='grey' onClick={() => onEdit(place)}>
                            {t('testing.address')}
                        </Button>
                    )}
                    {(over || !!send.error) && (
                        <Button isSecondary color='grey' isLoading={send.isPending} onClick={() => send.mutate()}>
                            {t('again')}
                        </Button>
                    )}
                    <Button onClick={onClose}>{t('close')}</Button>
                </div>
            </div>
        </Box>
    );
}
