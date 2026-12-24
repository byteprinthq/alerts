import { Button, Card, DropdownMenu, toast } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Ellipsis } from 'lucide-react';
import { useState } from 'react';
import { useApi, type All, type Place } from './api';
import { usePhrases } from './phrases';
import { Box, Dot, Wrong } from './ui';
import { ago, apart, clock, useWords } from './words';

export function Places({ all, manages, onNew, onEdit, onTest }: { all: All; manages: boolean; onNew: () => void; onEdit: (place: Place) => void; onTest: (place: Place) => void }) {
    const { t } = useWords();
    return (
        <Card className='alertx-places'>
            <div className='alertx-top'>
                <h2>{t('places.title')}</h2>
                {manages && all.places.length < all.limits.places && all.limits.kinds.length > 0 && (
                    <button type='button' className='alertx-link' onClick={onNew}>
                        {t('places.new')}
                    </button>
                )}
            </div>
            {all.places.length === 0 && <p className='alertx-none'>{t('places.none')}</p>}
            {all.places.length > 0 && all.places.length >= all.limits.places - 3 && <p className='alertx-quiet'>{t('places.used', { used: all.places.length, count: all.limits.places })}</p>}
            <ul className='alertx-rows'>
                {all.places.map((place) => (
                    <Row key={place.id} place={place} all={all} manages={manages} onEdit={onEdit} onTest={onTest} />
                ))}
            </ul>
        </Card>
    );
}

function Row({ place, all, manages, onEdit, onTest }: { place: Place; all: All; manages: boolean; onEdit: (place: Place) => void; onTest: (place: Place) => void }) {
    const { t, locale, problem } = useWords();
    const say = usePhrases();
    const api = useApi();
    const queries = useQueryClient();
    const [open, setOpen] = useState<'delete' | 'key' | null>(null);
    const again = () => queries.invalidateQueries({ queryKey: api.key('all') });
    const turn = useMutation({ mutationFn: (on: boolean) => api.put(`/places/${place.id}/on`, { on }), onError: (error) => toast.error(problem(error)), onSettled: again });
    const take = useMutation({ mutationFn: () => api.post(`/places/${place.id}/take`), onError: (error) => toast.error(problem(error)), onSettled: again });
    const remove = useMutation({ mutationFn: () => api.remove(`/places/${place.id}`), onSuccess: () => (setOpen(null), void again()) });
    const old = place.stops === 'owner';
    const own = !(place.kind === 'mail' || place.bot) || place.mine;
    const works = place.stops === null || place.stops === 'paused';
    const uses = all.rules.filter((rule) => rule.places.includes(place.id));
    const loses = uses.filter((rule) => rule.places.length === 1);
    const keeps = uses.filter((rule) => rule.places.length > 1);
    const tested = place.tested && ['sent', 'failed', 'dropped'].includes(place.tested.state) ? place.tested : null;
    return (
        <li className='alertx-row'>
            <div className='alertx-row-text'>
                <h3 className='alertx-row-name'>
                    <Dot tone={place.stops === null ? 'good' : place.note === 'hand' ? 'off' : 'warn'} />
                    {old ? t('places.old') : say.place(place)}
                </h3>
                {place.stops ? (
                    <p className='alertx-why'>
                        {t(`stopped.${place.stops === 'paused' ? (place.note ?? 'hand') : place.stops}`)}{' '}
                        {place.note === 'gone' && manages && (
                            <button type='button' className='alertx-link' onClick={() => onEdit(place)}>
                                {t('testing.address')}
                            </button>
                        )}
                    </p>
                ) : (
                    <p className='alertx-quiet'>
                        {[place.by && t('places.by', { name: apart(place.by) }), place.quiet && t('places.quiet', { from: clock(place.quiet.from, locale), to: clock(place.quiet.to, locale) })].filter(Boolean).map((text, at) => (
                            <span key={at} className='alertx-bit'>{text}</span>
                        ))}
                    </p>
                )}
                {tested && <p className='alertx-quiet'>{t(tested.state !== 'sent' ? 'places.tested_not' : place.kind === 'mail' ? 'places.tested_mail' : place.bot ? 'places.tested_bot' : 'places.tested', { when: ago(tested.sent ?? tested.last, locale) })}</p>}
            </div>
            {manages && (
                <div className='alertx-row-acts'>
                    {works && (
                        <Button size='small' isSecondary color='grey' onClick={() => onTest(place)}>
                            {t('places.test')}
                        </Button>
                    )}
                    {!own || old || !['person', 'access'].includes(place.stops ?? '') ? null : (
                        <Button size='small' isSecondary color='grey' isLoading={take.isPending} onClick={() => take.mutate()}>
                            {t('places.take')}
                        </Button>
                    )}
                    <DropdownMenu
                        triggerClassName='alertx-plain'
                        triggerContent={
                            <>
                                <Ellipsis aria-hidden />
                                <span className='alertx-hidden'>{t('more', { name: place.name ?? t('places.old') })}</span>
                            </>
                        }
                    >
                        {own && !old && <DropdownMenu.Item onClick={() => onEdit(place)}>{t('edit')}</DropdownMenu.Item>}
                        {works && (place.stops === null || own) && <DropdownMenu.Item onClick={() => turn.mutate(place.stops !== null)}>{t(place.stops === null ? 'places.pause' : 'places.resume')}</DropdownMenu.Item>}
                        {place.signed && !old && <DropdownMenu.Item onClick={() => setOpen('key')}>{t(place.key ? 'places.key' : 'keys.new')}</DropdownMenu.Item>}
                        <DropdownMenu.Item danger onClick={() => setOpen('delete')}>
                            {t('delete')}
                        </DropdownMenu.Item>
                    </DropdownMenu>
                </div>
            )}
            <Box open={open === 'delete'} onClose={() => setOpen(null)} title={t('places.delete')} description={t('places.delete_about')}>
                <p className='alertx-sentence'>{old ? t('places.old') : say.place(place)}</p>
                {([['places.loses', loses], ['places.keeps', keeps]] as const).map(([word, rules]) =>
                    rules.length ? (
                        <div key={word} className='alertx-group'>
                            <p className='alertx-quiet'>{t(word)}</p>
                            <ul className='alertx-names'>
                                {rules.map((rule) => (
                                    <li key={rule.id}>{say.when(rule)}</li>
                                ))}
                            </ul>
                        </div>
                    ) : null,
                )}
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
            {open === 'key' && <Key place={place} onClose={() => setOpen(null)} />}
        </li>
    );
}

/** Asked for when the dialog is opened, and forgotten when it is closed. */
function Key({ place, onClose }: { place: Place; onClose: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const [key, setKey] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);
    const ask = useMutation({ mutationFn: (fresh: boolean) => api.post<{ key: string }>(`/places/${place.id}/key`, { new: fresh }), onSuccess: (answer) => (setKey(answer.key), setCopied(false)) });
    return (
        <Box open onClose={onClose} title={t('keys.title')} description={t('keys.about')}>
            <div className='alertx-form'>
                {!place.key && <p className='alertx-sentence'>{t(key ? 'keys.once' : 'keys.others')}</p>}
                {key && <code className='alertx-key alertx-in' dir='ltr'>{key}</code>}
                {(key || !place.key) && <p className='alertx-quiet'>{t('keys.new_about')}</p>}
                <Wrong error={ask.error} />
                <div className='alertx-ends'>
                    {(key || !place.key) && (
                        <Button isSecondary color='grey' isLoading={ask.isPending} onClick={() => ask.mutate(true)}>
                            {t('keys.new')}
                        </Button>
                    )}
                    {key ? (
                        <Button onClick={() => void navigator.clipboard?.writeText(key).then(() => setCopied(true))}>{t(copied ? 'keys.copied' : 'keys.copy')}</Button>
                    ) : (
                        place.key && (
                            <Button isLoading={ask.isPending} onClick={() => ask.mutate(false)}>
                                {t('places.key')}
                            </Button>
                        )
                    )}
                </div>
            </div>
        </Box>
    );
}
