import { Button, cn, Dialog, Spinner } from '@pterodactyl/sdk';
import { useId, type ButtonHTMLAttributes, type ComponentProps, type ReactNode } from 'react';
import { useWords } from './words';
import { mark } from './mark';

/** Loading and "did not work", the same everywhere. */
export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t, problem } = useWords();
    return error ? (
        <div role='alert' className='alertx-problem'>
            <p>{problem(error)}</p>
            <Button isSecondary color='grey' onClick={again}>
                {t('again')}
            </Button>
        </div>
    ) : (
        <div className='alertx-waiting'>
            <Spinner />
        </div>
    );
}

export const Wrong = ({ error }: { error: unknown }) => {
    const { problem } = useWords();
    return error ? (
        <p role='alert' className='alertx-wrong'>
            {problem(error)}
        </p>
    ) : null;
};

export type Tone = 'good' | 'bad' | 'warn' | 'busy' | 'off';

/** A small dot in front of a word. The word says it, the colour only helps. */
export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className={cn('alertx-dot', `alertx-dot-${tone}`)} />;

/** A button that is only its sign, without a box around it. */
export const Plain = ({ label, className, ...rest }: { label: string } & ButtonHTMLAttributes<HTMLButtonElement>) => (
    <button type='button' aria-label={label} title={label} className={cn('alertx-plain', className)} {...rest} />
);

export function Field({ label, help, wrong, children }: { label: string; help?: ReactNode; wrong?: string; children: (id: string, described: string | undefined) => ReactNode }) {
    const id = useId();
    const about = [help && `${id}-about`, wrong && `${id}-wrong`].filter(Boolean).join(' ') || undefined;
    return (
        <div className='alertx-field' data-wrong={wrong ? true : undefined}>
            <label htmlFor={id}>{label}</label>
            {children(id, about)}
            {wrong && (
                <p id={`${id}-wrong`} role='alert' className='alertx-wrong'>
                    {wrong}
                </p>
            )}
            {help && (
                <p id={`${id}-about`} className='alertx-quiet'>
                    {help}
                </p>
            )}
        </div>
    );
}

/** After the sentences stand there: to the first field that has one. */
export const toWrong = (form: HTMLElement | null) => requestAnimationFrame(() => form?.querySelector<HTMLElement>('[data-wrong] :is(input, button, select)')?.focus());

/** One or several of a few, as small buttons. The chosen ones have the edge in the accent colour. */
export function Picks<T extends string | number>({ label, options, picked, onPick, one }: { label: string; options: { value: T; label: string; disabled?: boolean; why?: string }[]; picked: T[]; onPick: (value: T) => void; one?: boolean }) {
    return (
        <div role={one ? 'radiogroup' : 'group'} aria-label={label} className='alertx-picks'>
            {options.map(({ value, label, disabled, why }) => {
                const on = picked.includes(value);
                return (
                    <button key={value} type='button' {...(one ? { role: 'radio', 'aria-checked': on } : { 'aria-pressed': on })} data-on={on || undefined} disabled={disabled} title={why} onClick={() => onPick(value)}>
                        {label}
                    </button>
                );
            })}
        </div>
    );
}

/** A dialog of the panel in the direction of the language. */
export function Box({ children, title, description, ...rest }: ComponentProps<typeof Dialog>) {
    const { dir } = useWords();
    return (
        <Dialog title={<span dir={dir} className={dir === 'rtl' ? 'alertx-turn alertx-flip' : 'alertx-turn'}>{title}</span>} description={description && <span dir={dir} className='alertx-turn alertx-quiet'>{description}</span>} {...rest}>
            <div ref={mark} dir={dir} className='alertx-box'>
                {children}
            </div>
        </Dialog>
    );
}
