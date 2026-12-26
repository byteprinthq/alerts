import { http, httpErrorToHuman, useCurrentServer } from '@pterodactyl/sdk';
import { createContext, useContext } from 'react';

export type PlaceKind = 'zrzur' | 'web' | 'mail' | 'telegram' | 'ntfy' | 'slack';
/** What a person picks. `bot` is a place of the kind Zrzur without an address: the private chat with Zrzur Bot. */
export type Choice = PlaceKind | 'bot';
export const choiceOf = (place: { kind: PlaceKind; bot: boolean }): Choice => (place.bot ? 'bot' : place.kind);
/** Zrzur first, where the bot is there; what a person has only once is left out when they have it. */
export function choices(all: All): Choice[] {
    const kinds: Choice[] = all.bot && all.limits.kinds.includes('zrzur') ? ['bot', ...all.limits.kinds] : all.limits.kinds;
    const has = (which: Choice) => all.places.some((one) => one.mine && choiceOf(one) === which);
    return kinds.filter((kind) => !((kind === 'mail' || kind === 'bot') && has(kind)));
}
export interface Place {
    id: number;
    kind: PlaceKind;
    bot: boolean;
    /** null: it belonged to a former owner */
    name: string | null;
    host: string | null;
    by: string | null;
    mine: boolean;
    language: string;
    zone: string;
    quiet: { from: string; to: string } | null;
    together: number;
    most: number;
    stops: 'owner' | 'person' | 'access' | 'kind' | 'paused' | null;
    note: 'failing' | 'gone' | 'hand' | null;
    signed: boolean;
    /** whether the reader may see its key */
    key: boolean;
    tested: Post | null;
}
export interface Options {
    minutes?: number;
    over?: number;
    gap?: number;
}
export interface Draft {
    kind: string;
    options: Options;
    again: boolean;
    urgent: boolean;
    places: number[];
}
export interface Rule extends Draft {
    id: number;
    on: boolean;
    by: string;
}
export interface Post {
    id: number;
    place: number;
    kind: string;
    good: boolean;
    test: boolean;
    state: 'waiting' | 'busy' | 'sent' | 'failed' | 'dropped';
    note: string | null;
    code: number | null;
    tries: number;
    parts: { name: string; link: string; count: number; first: number; last: number; values: { names?: string[]; who?: string[]; percent?: number; over?: number; minutes?: number; files?: number } }[];
    due: string | null;
    sent: string | null;
    first: string;
    last: string;
}
export interface Monitor {
    host: string;
    by: string | null;
    called: string | null;
    good: boolean | null;
    stops: string | null;
}
export interface All {
    /** the push address of an uptime monitor; null on the page of the owner of the panel */
    monitor: Monitor | null;
    places: Place[];
    /** Zrzur Bot is there */
    bot: boolean;
    rules: Rule[];
    /** alerts about what the reader may not see */
    hidden: number;
    limits: { rules: number; places: number; most: number; days: number; kinds: PlaceKind[] };
    kinds: string[];
    knows: { memory: boolean; disk: boolean; cpu: boolean };
    language: string;
    me: string;
}

export const MEASURES = ['memory', 'disk', 'cpu'];
export const AGAIN = ['crash', 'offline', 'memory', 'disk', 'cpu', 'install_failed', 'backup_failed', 'node'];
export const GROUPS: Record<string, string[]> = {
    run: ['crash', 'offline', 'back', 'start', 'stop'],
    load: MEASURES,
    done: ['backup_failed', 'backup_done', 'install_failed', 'installed'],
    people: ['helper_added', 'helper_removed', 'files_deleted', 'backup_deleted', 'database_password', 'password'],
    node: ['node'],
};
export const usual = (kind: string): Options => (kind === 'offline' ? { minutes: 10 } : kind === 'node' ? { minutes: 5 } : MEASURES.includes(kind) ? { minutes: 5, over: 90, gap: 60 } : {});

/** The page of the owner of the panel has no server. */
export const Owner = createContext(false);
export const useOwner = () => useContext(Owner);

export function useApi() {
    const owner = useOwner();
    const uuid = useCurrentServer()?.attributes.uuid;
    const at = owner ? '/api/admin/extensions/alerts' : `/api/client/servers/${uuid}/extensions/alerts`;
    return {
        key: (...rest: (string | number)[]) => ['alerts', owner ? 'panel' : (uuid ?? ''), ...rest],
        get: async <T>(path: string) => (await http.get<T>(at + path)).data,
        post: async <T = unknown>(path: string, body: object = {}) => (await http.post<T>(at + path, body)).data,
        put: async <T = unknown>(path: string, body: object) => (await http.put<T>(at + path, body)).data,
        remove: async (path: string) => {
            await http.delete(at + path);
        },
    };
}

type Say = (key: string, values?: Record<string, string | number>) => string;

/** Fields a refused word belongs to, so that it stands where something can be changed. */
const fields: Record<string, string> = { name: 'name', quiet: 'quiet', most: 'most', together: 'together', zone: 'zone', language: 'language', start: 'url', port: 'url', private: 'url', unknown: 'url', unreachable: 'url', no_place: 'places', token_telegram: 'token', token_ntfy: 'token', chat_telegram: 'chat' };
export const fieldOf = (error: unknown): string | undefined => {
    const stop = (error as { response?: { data?: { stop?: string } } } | null)?.response?.data?.stop;
    return stop && (/^(address|cut|number)_/.test(stop) ? 'url' : fields[stop]);
};

/** Our own answers carry a word when something cannot be done; the languages have a sentence for each. */
export function problem(t: Say, error: unknown): string {
    const { stop, about = {} } = (error as { response?: { data?: { stop?: string; about?: Record<string, string | number> } } } | null)?.response?.data ?? {};
    if (typeof stop !== 'string') return httpErrorToHuman(error);
    const said = t(`stops.${stop}`, { count: '', least: '', most: '', ports: '', ...about });
    return said === `stops.${stop}` ? t('stops.other') : said;
}
