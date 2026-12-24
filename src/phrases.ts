import type { Draft, Place, Post } from './api';
import { choiceOf, useOwner } from './api';
import { apart, list, percent, span, useWords } from './words';

/** Alerts and messages as sentences. */
export function usePhrases() {
    const { t, locale } = useWords();
    const owner = useOwner();
    const place = (one: Place): string => (one.name === null ? t('to.old') : t(`to.${choiceOf(one)}`, { name: apart(one.name), host: apart(one.host ?? '') }));
    return {
        place,
        when: ({ kind, options }: Pick<Draft, 'kind' | 'options'>) => t(`${owner ? 'any' : 'when'}.${kind}`, { span: span((options.minutes ?? 0) * 60, locale), percent: percent(options.over ?? 0, locale) }),
        who: (places: Place[]) => (places.length ? list(places.map(place), locale) : t('rules.nobody')),
        times: (count: number) => t(`times.${new Intl.PluralRules(locale).select(count)}`, { count }),
        lost: (count: number) => t(`lost.${new Intl.PluralRules(locale).select(count)}`, { count }),
        hidden: (count: number) => t(`hidden.${new Intl.PluralRules(locale).select(count)}`, { count }),
        what: (post: Post) => (post.good ? t('good', { what: t(`name.${post.kind}`) }) : t(`name.${post.kind}`)),
    };
}
