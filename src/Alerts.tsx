import { Button, Card, PageHeading } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { choices, useApi, useOwner, type All, type Place, type Choice, type Rule } from './api';
import { History } from './History';
import { Monitor } from './Monitor';
import { PlaceForm } from './PlaceForm';
import { Places } from './Places';
import { Ready } from './Ready';
import { RuleForm } from './RuleForm';
import { Rules } from './Rules';
import { Testing } from './Testing';
import { Box, Pending } from './ui';
import { useWords } from './words';
import { useStep } from './step';

type Open = { what: 'rule'; rule?: Rule } | { what: 'place'; place?: Place; kind?: Choice } | { what: 'test'; place: Place } | { what: 'ready' } | null;

/** What you hear about, where it goes and what was sent. The same for one server and for the owner of the panel. */
export function Alerts({ manages }: { manages: boolean }) {
    const { t, dir, waits } = useWords();
    const api = useApi();
    const owner = useOwner();
    const [view, setView] = useStep<'all' | 'history'>('all', (one) => (one === 'all' ? '' : one), (name) => (name === 'history' ? name : undefined));
    const [open, setOpen] = useState<Open>(null);
    const all = useQuery({ queryKey: api.key('all'), queryFn: () => api.get<All>('/'), refetchInterval: 30_000 });
    const close = () => setOpen(null);
    return (
        <div className='alertx-root' dir={dir}>
            {!all.data || waits ? (
                <>
                    {!waits && <PageHeading title={t('title')} />}
                    <Pending error={all.error} again={() => void all.refetch()} />
                </>
            ) : view === 'history' ? (
                <History all={all.data} manages={manages} onEdit={(place) => setOpen({ what: 'place', place })} onClose={() => setView('all')} />
            ) : (
                <div className='alertx-page'>
                    <PageHeading
                        title={t('title')}
                        description={t(owner ? 'about_all' : 'about')}
                        actions={
                            all.data.places.length + all.data.rules.length + all.data.hidden > 0 ? (
                                <div className='alertx-acts'>
                                    <Button isSecondary color='grey' onClick={() => setView('history')}>
                                        {t('history.title')}
                                    </Button>
                                    {manages && all.data.places.length > 0 && all.data.rules.length + all.data.hidden > 0 && (
                                        <Button disabled={all.data.rules.length + all.data.hidden >= all.data.limits.rules} title={all.data.rules.length + all.data.hidden >= all.data.limits.rules ? t('stops.rules_full', { count: all.data.limits.rules }) : undefined} onClick={() => setOpen({ what: 'rule' })}>
                                            {t('new')}
                                        </Button>
                                    )}
                                </div>
                            ) : undefined
                        }
                    />
                    {all.data.places.length === 0 && all.data.rules.length + all.data.hidden === 0 ? (
                        <First all={all.data} manages={manages} onPick={(kind) => setOpen({ what: 'place', kind })} />
                    ) : (
                        <>
                            {all.data.rules.length + all.data.hidden === 0 ? (
                                <section className='alertx-first'>
                                    <h2>{t(manages ? 'first.next' : 'rules.none')}</h2>
                                    {manages && (
                                        <>
                                            <p className='alertx-quiet'>{t('first.next_about')}</p>
                                            <Ready all={all.data} />
                                            <div>
                                                <Button isSecondary color='grey' onClick={() => setOpen({ what: 'rule' })}>
                                                    {t('first.own')}
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </section>
                            ) : (
                                <Rules all={all.data} manages={manages} onEdit={(rule) => setOpen({ what: 'rule', rule })} onReady={() => setOpen({ what: 'ready' })} onPlace={() => setOpen({ what: 'place' })} />
                            )}
                            <Places all={all.data} manages={manages} onNew={() => setOpen({ what: 'place' })} onEdit={(place) => setOpen({ what: 'place', place })} onTest={(place) => setOpen({ what: 'test', place })} />
                        </>
                    )}
                    {!owner && <Monitor all={all.data} manages={manages} />}
                </div>
            )}
            {all.data && open?.what === 'rule' && <RuleForm all={all.data} rule={open.rule} onClose={close} />}
            {all.data && open?.what === 'place' && <PlaceForm all={all.data} place={open.place} kind={open.kind} onClose={close} onSaved={(place) => setOpen(open.place ? null : { what: 'test', place })} />}
            {open?.what === 'test' && <Testing place={open.place} manages={manages} onEdit={(place) => setOpen({ what: 'place', place })} onClose={close} />}
            {all.data && open?.what === 'ready' && (
                <Box open onClose={close} title={t('ready')} description={t('first.next_about')}>
                    <Ready all={all.data} />
                </Box>
            )}
        </div>
    );
}

function First({ all, manages, onPick }: { all: All; manages: boolean; onPick: (kind: Choice) => void }) {
    const { t } = useWords();
    if (!manages) return <Card><p className='alertx-none'>{t('first.none')}</p></Card>;
    return (
        <section className='alertx-first'>
            <h2>{t('first.title')}</h2>
            <p className='alertx-quiet'>{t(all.limits.kinds.length ? 'first.about' : 'first.no_kinds')}</p>
            <ul className='alertx-choices'>
                {choices(all).map((kind) => (
                    <li key={kind}>
                        <button type='button' className='alertx-choice' onClick={() => onPick(kind)}>
                            <span className='alertx-choice-name'>{t(`kind.${kind}`)}</span>
                            <span className='alertx-quiet'>{t(`place.how_${kind}`)}</span>
                        </button>
                    </li>
                ))}
            </ul>
        </section>
    );
}

