// Words whose name is put together in the code (`note.${…}`): every one the PHP or the page can ask for exists.
import { readdirSync, readFileSync } from 'node:fs';

const words = new Set();
const stack = [];
for (const line of readFileSync('resources/lang/en/ui.php', 'utf8').split('\n')) {
    const open = line.match(/^\s*'([^']+)'\s*=>\s*\[\s*$/);
    const word = line.match(/^\s*'([^']+)'\s*=>\s*['"]/);
    if (open) stack.push(open[1]);
    else if (word) words.add([...stack, word[1]].join('.'));
    else if (/^\s*\],/.test(line)) stack.pop();
}
const php = readdirSync('php').map((name) => readFileSync(`php/${name}`, 'utf8')).join('\n');
const found = (pattern) => [...php.matchAll(pattern)].map(([, word]) => word);
const kinds = ['crash', 'offline', 'back', 'start', 'stop', 'memory', 'disk', 'cpu', 'backup_failed', 'backup_done', 'install_failed', 'installed', 'helper_added', 'helper_removed', 'files_deleted', 'backup_deleted', 'database_password', 'password'];
const places = ['zrzur', 'web', 'mail'];
const wanted = [
    ...found(/(?:new Refused|Refused::class,)\s*\(?'(\w+)'/g).filter((one) => !one.endsWith('_')).map((one) => `stops.${one}`),
    ...places.filter((one) => one !== 'mail').map((one) => `stops.address_${one}`),
    ...['gone', 'missing', 'forbidden', 'refused', 'busy', 'trouble', 'moved', 'no_answer', 'slow', 'certificate', 'unknown', 'private', 'address', 'mail', 'quiet', 'limit', 'lost', 'owner', 'person', 'access', 'kind', 'paused', 'right'].map((one) => `note.${one}`),
    ...['failing', 'gone', 'hand', 'owner', 'person', 'access', 'kind'].map((one) => `stopped.${one}`),
    ...['waiting', 'busy', 'sent', 'failed', 'dropped'].map((one) => `state.${one}`),
    ...places.flatMap((one) => [`to.${one}`, `kind.${one}`, `place.how_${one}`]),
    ...kinds.flatMap((one) => [`when.${one}`, `any.${one}`, `name.${one}`]), 'any.node', 'name.node', 'name.test',
    ...['trouble', 'full', 'guard', 'open', 'nodes'].flatMap((one) => [`set.${one}`, `set.${one}_about`]),
];
const missing = [...new Set(wanted)].filter((one) => !words.has(one));
missing.forEach((one) => console.error(`${one} is missing`));
console.log(missing.length ? `${missing.length} to fix` : `${new Set(wanted).size} words with a name put together are there`);
process.exitCode = missing.length ? 1 : 0;
