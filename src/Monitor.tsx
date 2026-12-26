import { Button, Card, Input } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, type All } from './api';
import { Box, Dot, Field, Wrong } from './ui';
import { ago, apart, useWords } from './words';

/** The push address of an uptime monitor: called once a minute while the server runs. */
export function Monitor({ all, manages }: { all: All; manages: boolean }) {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const queries = useQueryClient();
    const [open, setOpen] = useState<'set' | 'remove' | null>(null);
    const [url, setUrl] = useState('');
    const monitor = all.monitor;
    const done = () => (setOpen(null), setUrl(''), queries.invalidateQueries({ queryKey: api.key('all') }));
    const save = useMutation({ mutationFn: () => api.put('/monitor', { url: url.trim() }), onSuccess: done });
    const remove = useMutation({ mutationFn: () => api.remove('/monitor'), onSuccess: done });
    const allowed = all.limits.kinds.includes('web');
    if (!monitor && (!manages || !allowed)) return null;
    const state = monitor?.stops ? 'stops' : monitor?.good === false ? 'failed' : monitor?.called ? 'good' : 'waits';
    return (
        <Card className='alertx-places alertx-monitor'>
            <div className='alertx-top'>
                <h2>{t('monitor.title')}</h2>
                {!monitor && (
                    <button type='button' className='alertx-link' onClick={() => setOpen('set')}>
                        {t('monitor.set')}
                    </button>
                )}
            </div>
            <p className='alertx-quiet'>{t('monitor.about')}</p>
            {monitor && (
                <>
                    <p className='alertx-sentence'>
                        <Dot tone={state === 'good' ? 'good' : state === 'waits' ? 'off' : 'bad'} />{' '}
                        {t(`monitor.${state}`, { host: apart(monitor.host), when: monitor.called ? ago(monitor.called, locale) : '' })}
                    </p>
                    {manages && (
                        <div className='alertx-acts'>
                            <button type='button' className='alertx-link' onClick={() => setOpen('set')}>
                                {t('monitor.change')}
                            </button>
                            <button type='button' className='alertx-link' onClick={() => setOpen('remove')}>
                                {t('monitor.remove')}
                            </button>
                        </div>
                    )}
                </>
            )}
            <Box open={open === 'set'} onClose={() => setOpen(null)} title={t('monitor.title')} description={t('monitor.how')}>
                <form
                    noValidate
                    className='alertx-form'
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (url.trim() && !save.isPending) save.mutate();
                    }}
                >
                    <Field label={t('monitor.url')} wrong={save.error ? problem(save.error) : undefined}>
                        {(id, about) => <Input id={id} aria-describedby={about} aria-invalid={!!save.error} type='url' dir='ltr' inputMode='url' autoComplete='off' spellCheck={false} maxLength={1000} placeholder='https://' value={url} onChange={(event) => (save.reset(), setUrl(event.target.value))} />}
                    </Field>
                    <div className='alertx-ends'>
                        <Button type='button' isSecondary color='grey' onClick={() => setOpen(null)}>
                            {t('cancel')}
                        </Button>
                        <Button type='submit' disabled={!url.trim()} isLoading={save.isPending}>
                            {t('save')}
                        </Button>
                    </div>
                </form>
            </Box>
            <Box open={open === 'remove'} onClose={() => setOpen(null)} title={t('monitor.remove')} description={t('monitor.remove_about')}>
                <Wrong error={remove.error} />
                <div className='alertx-ends'>
                    <Button isSecondary color='grey' onClick={() => setOpen(null)}>
                        {t('cancel')}
                    </Button>
                    <Button color='red' isLoading={remove.isPending} onClick={() => remove.mutate()}>
                        {t('delete')}
                    </Button>
                </div>
            </Box>
        </Card>
    );
}
