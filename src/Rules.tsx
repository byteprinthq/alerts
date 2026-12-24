import { Button, Card, DropdownMenu, Switch, toast } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Ellipsis } from 'lucide-react';
import { useState } from 'react';
import { useApi, type All, type Draft, type Rule } from './api';
import { usePhrases } from './phrases';
import { Box, Dot, Wrong } from './ui';
import { useWords } from './words';

export function Sentence({ all, draft }: { all: All; draft: Draft }) {
    const { t } = useWords();
    const say = usePhrases();
    // The two halves are put in bold where the sentence of the language has them.
    const parts = t('sentence', { when: '\u0001', who: '\u0002' }).split(/([\u0001\u0002])/);
    const places = all.places.filter((place) => draft.places.includes(place.id));
    return (
        <p className='alertx-sentence'>
            {parts.map((part, at) => (part === '\u0001' ? <span key={at}>{say.when(draft)}</span> : part === '\u0002' ? <strong key={at} className='alertx-word'>{say.who(places)}</strong> : part))}
        </p>
    );
}

export function Rules({ all, manages, onEdit, onReady, onPlace }: { all: All; manages: boolean; onEdit: (rule: Rule) => void; onReady: () => void; onPlace: () => void }) {
    const { t } = useWords();
    const say = usePhrases();
    return (
        <Card className='alertx-rules'>
            <div className='alertx-top'>
                <h2>{t('rules.title')}</h2>
                {manages && all.places.length > 0 && (
                    <button type='button' className='alertx-link' onClick={onReady}>
                        {t('ready')}
                    </button>
                )}
            </div>
            <ul className='alertx-rows'>
                {all.rules.map((rule) => (
                    <Row key={rule.id} rule={rule} all={all} manages={manages} onEdit={onEdit} onPlace={onPlace} />
                ))}
            </ul>
            {all.hidden > 0 && <p className='alertx-none'>{say.hidden(all.hidden)}</p>}
        </Card>
    );
}

function Row({ rule, all, manages, onEdit, onPlace }: { rule: Rule; all: All; manages: boolean; onEdit: (rule: Rule) => void; onPlace: () => void }) {
    const { t, problem } = useWords();
    const say = usePhrases();
    const api = useApi();
    const queries = useQueryClient();
    const [asking, setAsking] = useState(false);
    const again = () => queries.invalidateQueries({ queryKey: api.key('all') });
    const turn = useMutation({ mutationFn: (on: boolean) => api.put(`/rules/${rule.id}/on`, { on }), onError: (error) => toast.error(problem(error)), onSettled: again });
    const remove = useMutation({ mutationFn: () => api.remove(`/rules/${rule.id}`), onSuccess: () => (setAsking(false), void again()) });
    const extra = [rule.again && t('and_again'), rule.urgent && t('and_urgent')].filter(Boolean).join(' ');
    const name = t(`name.${rule.kind}`);
    return (
        <li className='alertx-row alertx-rule' data-off={!rule.on || undefined}>
            {manages ? <Switch checked={turn.isPending ? turn.variables : rule.on} disabled={turn.isPending} onChange={(on) => turn.mutate(on)} aria-label={t('turn', { name })} /> : <span className='alertx-quiet alertx-state'>{t(rule.on ? 'on' : 'off')}</span>}
            <div className='alertx-row-text'>
                <Sentence all={all} draft={rule} />
                {extra && <p className='alertx-quiet'>{extra}</p>}
                {rule.places.length === 0 && (
                    <p className='alertx-stopped'>
                        <Dot tone='warn' />
                        <span>{t('rules.nobody_help')}</span>
                        {manages && (
                            <button type='button' className='alertx-link' onClick={() => (all.places.some((place) => place.stops !== 'owner') ? onEdit(rule) : onPlace())}>
                                {t('rules.choose')}
                            </button>
                        )}
                    </p>
                )}
            </div>
            {manages && (
                <DropdownMenu
                    triggerClassName='alertx-plain'
                    triggerContent={
                        <>
                            <Ellipsis aria-hidden />
                            <span className='alertx-hidden'>{t('more', { name })}</span>
                        </>
                    }
                >
                    <DropdownMenu.Item onClick={() => onEdit(rule)}>{t('edit')}</DropdownMenu.Item>
                    <DropdownMenu.Item danger onClick={() => setAsking(true)}>
                        {t('delete')}
                    </DropdownMenu.Item>
                </DropdownMenu>
            )}
            <Box open={asking} onClose={() => setAsking(false)} title={t('rules.delete')} description={t('rules.delete_about')}>
                <p className='alertx-sentence'>{say.when(rule)}</p>
                <Wrong error={remove.error} />
                <div className='alertx-ends'>
                    <Button isSecondary color='grey' onClick={() => setAsking(false)}>
                        {t('cancel')}
                    </Button>
                    <Button color='red' isLoading={remove.isPending} onClick={() => remove.mutate()}>
                        {t('delete')}
                    </Button>
                </div>
            </Box>
        </li>
    );
}
