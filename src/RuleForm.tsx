import { Button, Select, Switch } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { AGAIN, GROUPS, MEASURES, useApi, useOwner, usual, type All, type Draft, type Rule } from './api';
import { usePhrases } from './phrases';
import { Sentence } from './Rules';
import { Box, Field, Picks, Wrong } from './ui';
import { percent, span, useWords } from './words';

/** The usual values, and the one that is set even if it is another. */
const steps = (usual: number[], now: number | undefined) => [...new Set([...usual, ...(now === undefined ? [] : [now])])].sort((a, b) => a - b);

export function RuleForm({ all, rule, onClose }: { all: All; rule?: Rule; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const owner = useOwner();
    const say = usePhrases();
    const queries = useQueryClient();
    const places = all.places.filter((place) => place.stops !== 'owner');
    const [wish, setWish] = useState<Draft>(() => {
        if (!rule) return { kind: 'crash', options: {}, again: true, urgent: false, places: places.slice(0, 1).map((place) => place.id) };
        const { kind, options, again, urgent } = rule;
        return { kind, options, again, urgent, places: rule.places.filter((id) => places.some((place) => place.id === id)) };
    });
    const save = useMutation({
        mutationFn: () => (rule ? api.put(`/rules/${rule.id}`, wish) : api.post('/rules', { rules: [wish] })),
        onSuccess: () => {
            void queries.invalidateQueries({ queryKey: api.key('all') });
            onClose();
        },
    });
    const [asked, setAsked] = useState(false);
    const who = useRef<HTMLFieldSetElement>(null);
    const change = (part: Partial<Draft>) => {
        if (save.error) save.reset();
        setWish((before) => ({ ...before, ...part }));
    };
    const { kind, options } = wish;
    const measure = MEASURES.includes(kind);
    const spans = (values: number[], now?: number) => steps(values, now).map((minutes) => ({ value: minutes, label: span(minutes * 60, locale) }));
    const hint = kind === 'crash' ? t('form.crash') : kind === 'offline' ? t('form.offline') : ['start', 'stop'].includes(kind) ? t('form.state') : kind === 'cpu' && !all.knows.cpu ? t('form.core') : measure && !all.knows[kind as 'memory'] ? t('form.no_limit') : measure ? t('form.load') : null;
    return (
        <Box open onClose={onClose} title={t(rule ? 'form.edit' : 'form.new')}>
            <div className='alertx-form'>
                <Sentence all={all} draft={wish} />
                <fieldset className='alertx-part'>
                    <legend>{t('form.when')}</legend>
                    {Object.entries(GROUPS).map(([group, kinds]) => {
                        const shown = kinds.filter((one) => all.kinds.includes(one));
                        return shown.length ? (
                            <div key={group} className='alertx-group'>
                                <p className='alertx-quiet'>{t(`group.${group}`)}</p>
                                <Picks one label={t(`group.${group}`)} picked={[kind]} options={shown.map((value) => ({ value, label: t(`name.${value}`) }))} onPick={(kind) => change({ kind, options: usual(kind), again: AGAIN.includes(kind) })} />
                            </div>
                        ) : null;
                    })}
                    {options.minutes !== undefined && (
                        <div className='alertx-fields'>
                            {measure && (
                                <Field label={t('form.over')}>
                                    {(id) => <Select id={id} value={options.over ?? 90} options={steps(kind === 'cpu' && (owner || !all.knows.cpu) ? [50, 75, 90, 95, 150, 200, 400] : [50, 70, 80, 90, 95, 99], options.over).map((value) => ({ value, label: percent(value, locale) }))} onChange={(over) => change({ options: { ...options, over: Number(over) } })} />}
                                </Field>
                            )}
                            <Field label={t('form.minutes')}>{(id) => <Select id={id} value={options.minutes ?? 5} options={spans(kind === 'node' ? [2, 3, 5, 10, 30, 60] : [1, 5, 10, 15, 30, 60, 180, 720], options.minutes)} onChange={(minutes) => change({ options: { ...options, minutes: Number(minutes) } })} />}</Field>
                            {measure && <Field label={t('form.gap')}>{(id) => <Select id={id} value={options.gap ?? 60} options={spans([15, 30, 60, 180, 360, 720, 1440], options.gap)} onChange={(gap) => change({ options: { ...options, gap: Number(gap) } })} />}</Field>}
                        </div>
                    )}
                    {hint && <p className='alertx-quiet'>{hint}</p>}
                </fieldset>
                <fieldset ref={who} className='alertx-part'>
                    <legend>{t('form.who')}</legend>
                    {asked && !wish.places.length && (
                        <p role='alert' className='alertx-wrong'>
                            {t('form.need')}
                        </p>
                    )}
                    <Picks label={t('form.who')} picked={wish.places} options={places.map((place) => ({ value: place.id, label: say.place(place) }))} onPick={(id) => change({ places: wish.places.includes(id) ? wish.places.filter((one) => one !== id) : [...wish.places, id] })} />
                    {AGAIN.includes(kind) && <Switch label={t('form.again')} checked={wish.again} onChange={(again) => change({ again })} />}
                    {all.places.some((place) => place.quiet) && <Switch label={t('form.urgent')} checked={wish.urgent} onChange={(urgent) => change({ urgent })} />}
                </fieldset>
                <Wrong error={save.error} />
                <div className='alertx-ends'>
                    <Button isSecondary color='grey' onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button isLoading={save.isPending} onClick={() => (setAsked(true), wish.places.length ? save.mutate() : who.current?.querySelector<HTMLElement>('button')?.focus())}>
                        {t('save')}
                    </Button>
                </div>
            </div>
        </Box>
    );
}
