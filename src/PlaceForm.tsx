import { Button, Input, Select, Switch } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { choiceOf, choices, fieldOf, useApi, type All, type Choice, type Place } from './api';
import { usePhrases } from './phrases';
import { Box, Field, Picks, toWrong, Wrong } from './ui';
import { apart, here, span, useWords, zones } from './words';

const languages: [string, string][] = [['en', 'English'], ['ar', 'العربية'], ['de', 'Deutsch'], ['fr', 'Français'], ['es', 'Español'], ['ru', 'Русский'], ['zh-Hans', '简体中文']];

export function PlaceForm({ all, place, kind: first, onClose, onSaved }: { all: All; place?: Place; kind?: Choice; onClose: () => void; onSaved: (place: Place) => void }) {
    const { t, locale, problem } = useWords();
    const say = usePhrases();
    const api = useApi();
    const queries = useQueryClient();
    const kinds = choices(all);
    const [kind, setKind] = useState<Choice>((place && choiceOf(place)) ?? first ?? kinds[0] ?? 'zrzur');
    /** Belongs to one person and has no address. */
    const own = kind === 'mail' || kind === 'bot';
    const [wish, setWish] = useState(() => ({ name: place?.name ?? '', url: '', token: '', chat: '', language: place?.language ?? all.language, zone: place?.zone ?? here(), quiet: place?.quiet ?? null, together: place?.together ?? 5, most: place?.most ?? Math.min(20, all.limits.most) }));
    const lost = place ? 0 : all.rules.filter((rule) => rule.places.length === 0).length;
    const [takes, setTakes] = useState(true);
    const [asked, setAsked] = useState(false);
    const form = useRef<HTMLFormElement>(null);
    const name = own && !wish.name.trim() ? all.me : wish.name.trim();
    const save = useMutation({
        mutationFn: () => {
            const typed = (value: string) => (own || !value.trim() ? undefined : value.trim());
            const body = { ...wish, name, url: typed(wish.url), token: typed(wish.token), chat: typed(wish.chat) };
            return place ? api.put<Place>(`/places/${place.id}`, body) : api.post<Place>('/places', { ...body, kind: kind === 'bot' ? 'zrzur' : kind, lost: lost > 0 && takes });
        },
        onSuccess: (saved) => {
            void queries.invalidateQueries({ queryKey: api.key('all') });
            onSaved(saved);
        },
        onError: () => toWrong(form.current),
    });
    const change = (part: Partial<typeof wish>) => {
        if (save.error) save.reset();
        setWish((before) => ({ ...before, ...part }));
    };
    const missing: Record<string, string> = {
        ...(!own && kind !== 'telegram' && !place && !wish.url.trim() && { url: t('need.url') }),
        // Token and chat belong together: a new place needs both, a changed one both or neither.
        ...(kind === 'telegram' && (!place || !!wish.chat.trim()) && !wish.token.trim() && { token: t('need.token') }),
        ...(kind === 'telegram' && (!place || !!wish.token.trim()) && !wish.chat.trim() && { chat: t('need.chat') }),
        ...(!name && { name: t('need.name') }),
        ...(wish.quiet && (!wish.quiet.from || !wish.quiet.to || wish.quiet.from === wish.quiet.to) && { quiet: t('stops.quiet') }),
        ...((wish.most < 1 || wish.most > all.limits.most) && { most: t('stops.most', { least: 1, most: all.limits.most }) }),
    };
    const refused = fieldOf(save.error);
    /** What is wrong with a field, as soon as somebody tried to save. */
    const wrong = (field: string) => (asked ? missing[field] : undefined) ?? (refused === field ? problem(save.error) : undefined);
    const steps = kind === 'zrzur';
    const address = kind === 'web' || kind === 'ntfy' || kind === 'slack' ? `place.url_${kind}` : 'place.url';
    const secret = (part: 'url' | 'token' | 'chat', label: string, help: string | undefined, hint: string) => (
        <Field label={label} help={help} wrong={wrong(part)}>
            {(id, about) => <Input id={id} aria-describedby={about} aria-invalid={!!wrong(part)} type={part === 'url' ? 'url' : 'text'} dir='ltr' inputMode={part === 'url' ? 'url' : 'text'} autoComplete='off' spellCheck={false} maxLength={part === 'url' ? 1000 : 200} placeholder={hint} value={wish[part]} onChange={(event) => change({ [part]: event.target.value })} />}
        </Field>
    );
    return (
        <Box open onClose={onClose} title={t(place ? 'places.edit' : 'places.new')}>
            <form
                ref={form}
                noValidate
                className='alertx-form'
                onSubmit={(event) => {
                    event.preventDefault();
                    setAsked(true);
                    if (Object.keys(missing).length) toWrong(form.current);
                    else if (!save.isPending) save.mutate();
                }}
            >
                {!place && kinds.length > 1 && (
                    <div className='alertx-group'>
                        <p className='alertx-label'>{t('place.kind')}</p>
                        <Picks one label={t('place.kind')} picked={[kind]} options={kinds.map((value) => ({ value, label: t(`kind.${value}`) }))} onPick={(kind) => (save.reset(), setKind(kind))} />
                    </div>
                )}
                {steps && !place && (
                    <ol className='alertx-steps'>
                        {[1, 2, 3, 4].map((step) => (
                            <li key={step}>{t(`step.${kind}_${step}`)}</li>
                        ))}
                    </ol>
                )}
                {own ? (
                    <p className='alertx-quiet'>{t(`place.how_${kind}`)}</p>
                ) : kind === 'telegram' ? (
                    <>
                        <p className='alertx-quiet'>{t('place.how_telegram')}</p>
                        <div className='alertx-fields'>
                            {secret('token', t('place.token'), undefined, place ? t('place.url_kept') : '123456:AA...')}
                            {secret('chat', t('place.chat'), undefined, place ? t('place.url_kept') : '-1001234567890')}
                        </div>
                    </>
                ) : (
                    <>
                        {secret('url', t(address), kind === 'zrzur' ? undefined : t(`place.how_${kind}`), place ? t('place.url_kept') : kind === 'ntfy' ? 'https://ntfy.sh/' : 'https://')}
                        {kind === 'ntfy' && secret('token', t('place.token_ntfy'), t(place ? 'place.token_ntfy_again' : 'place.token_ntfy_help'), '')}
                    </>
                )}
                <div className='alertx-fields'>
                    <Field label={t('place.name')} wrong={wrong('name')}>{(id, about) => <Input id={id} aria-describedby={about} aria-invalid={!!wrong('name')} maxLength={60} placeholder={own ? all.me : apart(t('place.name_like'))} value={wish.name} onChange={(event) => change({ name: event.target.value })} />}</Field>
                    <Field label={t('place.language')}>{(id) => <Select id={id} value={wish.language} options={languages.map(([value, label]) => ({ value, label }))} onChange={(language) => change({ language: String(language) })} />}</Field>
                    <Field label={t('place.zone')}>{(id) => <Select id={id} value={wish.zone} options={zones(wish.zone).map((value) => ({ value, label: value }))} onChange={(zone) => change({ zone: String(zone) })} />}</Field>
                </div>
                <div className='alertx-group'>
                    <Switch label={t('place.quiet')} description={t('place.quiet_about')} checked={!!wish.quiet} onChange={(on) => change({ quiet: on ? { from: '23:00', to: '07:00' } : null })} />
                    {wish.quiet && (
                        <div className='alertx-fields alertx-in'>
                            {(['from', 'to'] as const).map((end) => (
                                <Field key={end} label={t(`place.${end}`)} wrong={end === 'to' ? wrong('quiet') : undefined}>{(id, about) => <Input id={id} aria-describedby={about} type='time' value={wish.quiet?.[end] ?? ''} onChange={(event) => change({ quiet: { ...(wish.quiet ?? { from: '', to: '' }), [end]: event.target.value.slice(0, 5) } })} />}</Field>
                            ))}
                        </div>
                    )}
                </div>
                <div className='alertx-fields'>
                    <Field label={t('place.together')}>{(id) => <Select id={id} value={wish.together} options={[...new Set([0, 1, 5, 15, 30, 60, wish.together])].sort((a, b) => a - b).map((value) => ({ value, label: value ? t('place.every', { span: span(value * 60, locale) }) : t('place.at_once') }))} onChange={(together) => change({ together: Number(together) })} />}</Field>
                    <Field label={t('place.most')} help={t('place.most_about', { count: all.limits.most })} wrong={wrong('most')}>
                        {(id, about) => <Input id={id} aria-describedby={about} aria-invalid={!!wrong('most')} type='number' inputMode='numeric' min={1} max={all.limits.most} value={wish.most || ''} onChange={(event) => change({ most: Math.trunc(Number(event.target.value)) })} />}
                    </Field>
                </div>
                {lost > 0 && <Switch label={t('place.lost')} description={say.lost(lost)} checked={takes} onChange={setTakes} />}
                {!refused && <Wrong error={save.error} />}
                <div className='alertx-ends'>
                    <Button type='button' isSecondary color='grey' onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' isLoading={save.isPending}>
                        {t(place ? 'save' : 'places.save_test')}
                    </Button>
                </div>
            </form>
        </Box>
    );
}
