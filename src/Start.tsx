import { Button, Card, Dialog, http, Input, Label, Select, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { StarterIcon } from './icons';
import type { Overview } from './api';
import { useSend } from './api';
import { Field } from './Code';
import { useWords } from './words';
import { mark } from './mark';

export function Start({ data }: { data: Overview }) {
    const { t } = useWords();
    const save = useSend((value: { file?: string; preset?: string }, base) => http.put(`${base}/start`, value), () => toast.success(t('start_saved')));
    const project = data.project;
    if (!data.start || !project) return <Card className='appsx-card'>{t('no_start_variable')}</Card>;
    const files = [...new Set([data.start.value, ...project.files])].filter(Boolean);

    return (
        <Card className='appsx-card'>
            <h2 className='appsx-title'>{t('start_file')}</h2>
            <p className='appsx-quiet'>
                {t('start_about')} <bdi className='appsx-mono'>{data.start.name}</bdi>
            </p>
            <div className='appsx-form'>
                <Field label={t('start_file')}>
                    {(id) => <Select id={id} value={data.start?.value ?? ''} options={files.map((value) => ({ value, label: value }))} onChange={(file) => save.mutate({ file: String(file) })} />}
                </Field>
            </div>
            {Object.keys(project.presets).length > 0 && (
                <>
                    <h3 className='appsx-title'>{t('ready_starts')}</h3>
                    <ul className='appsx-list'>
                        {Object.entries(project.presets).map(([name, command]) => (
                            <li key={name} className='appsx-row'>
                                <code className='appsx-mono appsx-break' dir='ltr'>
                                    {command.join(' ')}
                                </code>
                                <Button isSecondary disabled={save.isPending} onClick={() => save.mutate({ preset: name })}>
                                    {t('use')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Card>
    );
}

export function Starters({ data }: { data: Overview }) {
    const { t, dir } = useWords();
    const [chosen, setChosen] = useState<string | null>(null);
    const [values, setValues] = useState<Record<string, string>>({});
    const put = useSend<unknown, string>((name, base) => http.post(`${base}/starters`, { name, values }), () => {
        setChosen(null);
        setValues({});
    });
    const one = data.starters.find((starter) => starter.name === chosen);
    const asks = data.can.secrets ? (one?.asks ?? []) : [];

    return (
        <Card className='appsx-card'>
            <h2 className='appsx-title'>{t('starters_title')}</h2>
            <p className='appsx-quiet'>{t('starters_about')}</p>
            <ul className='appsx-starters'>
                {data.starters.map(({ name, needs }) => (
                    <li key={name}>
                        <button type='button' className='appsx-starter' disabled={!!needs} onClick={() => setChosen(name)}>
                            <StarterIcon name={name} />
                            <span className='appsx-starter-words'>
                                <strong>{t(`starter.${name}`)}</strong>
                                <span className='appsx-quiet'>{t(`starter.${name}_about`)}</span>
                                {needs && <span className='appsx-help'>{t('needs', { needs })}</span>}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
            <Dialog open={!!one} onClose={() => setChosen(null)} title={chosen ? t(`starter.${chosen}`) : ''}>
                <form
                    ref={mark} className='appsx-ask appsx-stack'
                    dir={dir}
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (chosen) put.mutate(chosen);
                    }}
                >
                    <p>{t('starter_confirm')}</p>
                    {asks.map((name) => (
                        <div key={name} className='appsx-field'>
                            <Label htmlFor={`appsx-${name}`}>
                                <bdi className='appsx-mono'>{name}</bdi>
                            </Label>
                            <Input id={`appsx-${name}`} dir='ltr' type={name.endsWith('_ID') ? 'text' : 'password'} autoComplete='new-password' value={values[name] ?? ''} onChange={(event) => setValues({ ...values, [name]: event.target.value })} />
                        </div>
                    ))}
                    {asks.length > 0 && <p className='appsx-help'>{t('starter_later')}</p>}
                    <Dialog.Footer>
                        <Button type='button' isSecondary onClick={() => setChosen(null)}>
                            {t('cancel')}
                        </Button>
                        <Button type='submit' isLoading={put.isPending}>
                            {t('starter_go')}
                        </Button>
                    </Dialog.Footer>
                </form>
            </Dialog>
        </Card>
    );
}
