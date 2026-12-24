import { Button, Card } from '@pterodactyl/sdk';
import { useInfiniteQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronLeft } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { useApi, useOwner, type All, type Place, type Post } from './api';
import { usePhrases } from './phrases';
import { Dot, Pending, Picks, type Tone } from './ui';
import { ago, apart, exactly, list, percent, span, useWords } from './words';

const tones: Record<Post['state'], Tone> = { waiting: 'busy', busy: 'busy', sent: 'good', failed: 'bad', dropped: 'off' };

export function History({ all, manages, onEdit, onClose }: { all: All; manages: boolean; onEdit: (place: Place) => void; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [only, setOnly] = useState<'all' | 'failed'>('all');
    const top = useRef<HTMLHeadingElement>(null);
    useEffect(() => top.current?.focus(), []);
    const posts = useInfiniteQuery({
        queryKey: api.key('history', only),
        queryFn: ({ pageParam }) => api.get<{ posts: Post[]; more: boolean }>(`/history?only=${only}&before=${pageParam}`),
        initialPageParam: 0,
        getNextPageParam: (last) => (last.more ? last.posts.at(-1)?.id : undefined),
        refetchInterval: 15_000,
    });
    const shown = posts.data?.pages.flatMap((page) => page.posts) ?? [];
    return (
        <div className='alertx-page alertx-history'>
            <button type='button' className='alertx-back' onClick={onClose}>
                <ChevronLeft aria-hidden />
                {t('title')}
            </button>
            <header className='alertx-head'>
                <h1 ref={top} tabIndex={-1}>{t('history.title')}</h1>
                <p className='alertx-quiet'>
                    {t('history.about', { span: span(all.limits.days * 86_400, locale) })} {t('history.zones')}
                </p>
            </header>
            <Picks one label={t('history.title')} picked={[only]} options={(['all', 'failed'] as const).map((value) => ({ value, label: t(`history.${value}`) }))} onPick={setOnly} />
            {!posts.data ? (
                <Pending error={posts.error} again={() => void posts.refetch()} />
            ) : (
                <Card>
                    {shown.length ? (
                        <ul className='alertx-rows'>
                            {shown.map((post) => (
                                <Row key={post.id} post={post} all={all} onEdit={manages ? onEdit : undefined} />
                            ))}
                        </ul>
                    ) : (
                        <p className='alertx-none'>{t(only === 'failed' ? 'history.none_failed' : 'history.none')}</p>
                    )}
                </Card>
            )}
            {posts.hasNextPage && (
                <div>
                    <Button isSecondary color='grey' isLoading={posts.isFetchingNextPage} onClick={() => void posts.fetchNextPage()}>
                        {t('history.older')}
                    </Button>
                </div>
            )}
        </div>
    );
}

function Row({ post, all, onEdit }: { post: Post; all: All; onEdit?: (place: Place) => void }) {
    const { t, locale } = useWords();
    const owner = useOwner();
    const say = usePhrases();
    const place = all.places.find((place) => place.id === post.place);
    const names = post.parts.slice(0, 5).map((part) => apart(part.name));
    const count = post.parts.reduce((sum, part) => sum + part.count, 0);
    const about = [...new Set(post.parts.flatMap((part) => part.values.names ?? []))].slice(0, 5);
    const over = post.parts.length === 1 ? post.parts[0].values.percent : undefined;
    const at = post.sent ?? post.last;
    const zone = place?.zone ?? 'UTC';
    const [open, setOpen] = useState(false);
    const id = useId();
    return (
        <li className='alertx-row alertx-post'>
            <Dot tone={tones[post.state]} />
            <div className='alertx-row-text'>
                <h3 className='alertx-row-name'>
                    {say.what(post)}
                    {count > 1 && <span className='alertx-count'>{say.times(count)}</span>}
                </h3>
                <p className='alertx-quiet'>
                    {owner && !post.test && <span className='alertx-bit'>{list(names, locale)}{post.parts.length > 5 && ` +${post.parts.length - 5}`}</span>}
                    {over !== undefined && !post.good && <span className='alertx-bit'>{percent(over, locale)}</span>}
                    {about.length > 0 && <span className='alertx-bit'>{list(about.map(apart), locale)}</span>}
                    {place && <span className='alertx-bit'>{say.place(place)}</span>}
                </p>
                {(post.state !== 'sent' || post.note) && (
                    <p className='alertx-why'>
                        {post.note ? t(`note.${post.note}`) : t(`state.${post.state}`)} {post.state === 'waiting' && post.due && t('history.try', { when: ago(post.due, locale) })}
                        {post.note === 'gone' && place && place.stops !== 'owner' && onEdit && (
                            <button type='button' className='alertx-link' onClick={() => onEdit(place)}>
                                {t('testing.address')}
                            </button>
                        )}
                    </p>
                )}
            </div>
            <button type='button' className='alertx-when' aria-expanded={open} aria-controls={id} onClick={() => setOpen(!open)}>
                <time dateTime={at}>{ago(at, locale)}</time>
                <ChevronDown aria-hidden />
                <span className='alertx-hidden'>{t('testing.details')}</span>
            </button>
            {open && (
                <dl id={id} className='alertx-facts alertx-in'>
                    <dt>{t(post.state === 'sent' ? 'history.sent' : 'history.last')}</dt>
                    <dd>{t('history.at', { time: exactly(at, locale, zone), zone })}</dd>
                    {exactly(post.first, locale, zone) !== exactly(at, locale, zone) && (
                        <>
                            <dt>{t('history.first')}</dt>
                            <dd>{t('history.at', { time: exactly(post.first, locale, zone), zone })}</dd>
                        </>
                    )}
                    {post.tries > 1 && (
                        <>
                            <dt>{t('history.tries')}</dt>
                            <dd>{post.tries}</dd>
                        </>
                    )}
                    {post.code && place?.host && (
                        <>
                            <dt>{t('history.answer')}</dt>
                            <dd>{t('testing.answer', { host: apart(place.host), code: post.code })}</dd>
                        </>
                    )}
                </dl>
            )}
        </li>
    );
}
