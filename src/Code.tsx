import { Button, Card, CopyOnClick, Dialog, http, Input, Label, Select, Switch } from '@pterodactyl/sdk';
import { useId, useState, type ReactNode } from 'react';
import type { Overview, Plan } from './api';
import { useSend } from './api';
import { when } from './Status';
import { useWords } from './words';
import { mark } from './mark';

export function Field({ label, help, children }: { label: string; help?: ReactNode; children: (id: string) => ReactNode }) {
    const id = useId();
    return (
        <div className='appsx-field'>
            <Label htmlFor={id}>{label}</Label>
            {children(id)}
            {help && <p className='appsx-help'>{help}</p>}
        </div>
    );
}

export function Code({ data }: { data: Overview }) {
    const { t, locale } = useWords();
    const { code, can, plan } = data;
    const [form, setForm] = useState({ address: code.address ?? '', branch: code.branch, folder: code.folder, username: code.username, token: '' });
    const [hidden, setHidden] = useState(!code.has_token);
    const [preview, setPreview] = useState<Plan | null>(null);
    const [theirs, setTheirs] = useState<string[]>([]);
    const [restart, setRestart] = useState(true);
    const [hook, setHook] = useState<{ url: string; secret: string } | null>(null);
    const [forget, setForget] = useState(false);
    const [priv, setPriv] = useState(code.has_token);

    const save = useSend((_: void, base) => http.put(`${base}/code`, { ...form, token: priv ? form.token : '' }), () => {
        setForm((now) => ({ ...now, token: '' }));
        setHidden(false);
    });
    const look = useSend<Plan, string | null>((commit, base) => http.post<Plan>(`${base}/code/look`, commit ? { commit } : {}), (found) => {
        setTheirs([]);
        setPreview(found);
    });
    const get = useSend((_: void, base) => http.post(`${base}/code/get`, { commit: preview?.commit, theirs, restart: restart && canRestart }), () => setPreview(null));
    const auto = useSend((value: { auto: string; every: number }, base) => http.put(`${base}/code/auto`, value), () => setHook(null));
    const showHook = useSend<{ url: string; secret: string }, boolean>((fresh, base) => http.post(`${base}/code/hook`, { new: fresh }), setHook);
    const remove = useSend((_: void, base) => http.delete(`${base}/code`), () => {
        setForget(false);
        setForm({ address: '', branch: '', folder: '', username: '', token: '' });
    });
    const canRestart = data.state !== null;
    const running = data.job?.state === 'running';
    const changed = preview ? preview.counts.added + preview.counts.changed + preview.counts.removed : 0;
    const set = (key: keyof typeof form) => (event: { target: { value: string } }) => setForm({ ...form, [key]: event.target.value });

    return (
        <div className='appsx-stack'>
            {can.code && code.address && (
                <Card className='appsx-card appsx-row'>
                    <div>
                        <p className='appsx-mono appsx-break' dir='ltr'>
                            {code.address.replace(/^https?:\/\//, '')} ({code.branch})
                        </p>
                        {code.paused && <p className='appsx-quiet'>{t('paused')}</p>}
                    </div>
                    <Button isLoading={look.isPending && !look.variables} disabled={running || look.isPending} onClick={() => look.mutate(null)}>
                        {t('get_newest')}
                    </Button>
                </Card>
            )}
            {can.code && (
                <Card className='appsx-card'>
                    <h2 className='appsx-title'>{t('repository')}</h2>
                    {!code.address && <p className='appsx-quiet'>{t('repository_about')}</p>}
                    <form
                        className='appsx-form'
                        onSubmit={(event) => {
                            event.preventDefault();
                            save.mutate();
                        }}
                    >
                        <div className='appsx-wide'>
                            <Field label={t('address')}>{(id) => <Input id={id} dir='ltr' required value={form.address} onChange={set('address')} placeholder='https://github.com/you/bot.git' />}</Field>
                        </div>
                        <Field label={t('branch')} help={t('branch_help')}>{(id) => <Input id={id} dir='ltr' value={form.branch} onChange={set('branch')} />}</Field>
                        <Field label={t('folder')} help={t('folder_help')}>{(id) => <Input id={id} dir='ltr' value={form.folder} onChange={set('folder')} />}</Field>
                        {plan.private && (
                            <div className='appsx-wide'>
                                <Switch label={t('private')} checked={priv} onChange={setPriv} />
                            </div>
                        )}
                        {plan.private && priv && (
                            <>
                                <Field label={t('username')} help={t('username_help')}>{(id) => <Input id={id} dir='ltr' autoComplete='off' value={form.username} onChange={set('username')} />}</Field>
                                <Field label={t('token')} help={t('token_help')}>
                                    {(id) => <Input id={id} dir='ltr' type='password' autoComplete='new-password' value={form.token} onChange={set('token')} placeholder={hidden ? '' : t('stored')} />}
                                </Field>
                            </>
                        )}
                        <div className='appsx-wide appsx-actions'>
                            <Button type='submit' isSecondary={!!code.address} isLoading={save.isPending}>
                                {t('connect')}
                            </Button>
                            {code.address && (
                                <Button isSecondary color='red' onClick={() => setForget(true)}>
                                    {t('disconnect')}
                                </Button>
                            )}
                        </div>
                    </form>
                </Card>
            )}
            {can.code && code.address && plan.autodeploys > 0 && (
                <Card className='appsx-card'>
                    <h2 className='appsx-title'>{t('automatic')}</h2>
                    <div className='appsx-form'>
                        <Field label={t('how')}>
                            {(id) => <Select id={id} value={code.auto} options={(['off', 'hook', 'time'] as const).map((value) => ({ value, label: t(`auto.${value}`) }))} onChange={(value) => auto.mutate({ auto: String(value), every: code.every })} />}
                        </Field>
                        {code.auto === 'time' && (
                            <Field label={t('every')}>
                                {(id) => (
                                    <Select
                                        id={id}
                                        value={code.every}
                                        options={[...new Set([plan.every, 15, 60, 360, 1440, code.every])].filter((one) => one >= plan.every).sort((a, b) => a - b).map((value) => ({ value, label: t('minutes', { count: value }) }))}
                                        onChange={(value) => auto.mutate({ auto: 'time', every: Number(value) })}
                                    />
                                )}
                            </Field>
                        )}
                        {code.auto === 'hook' && (
                            <div className='appsx-wide appsx-stack'>
                                {hook ? (
                                    <>
                                        <p className='appsx-help'>{t('hook_help')}</p>
                                        {(['url', 'secret'] as const).map((part) => (
                                            <div key={part}>
                                                <Label>{t(`hook_${part}`)}</Label>
                                                <CopyOnClick text={hook[part]}>
                                                    <code className='appsx-line' dir='ltr'>
                                                        {hook[part]}
                                                    </code>
                                                </CopyOnClick>
                                            </div>
                                        ))}
                                        <Button isSecondary color='red' onClick={() => showHook.mutate(true)}>
                                            {t('hook_new')}
                                        </Button>
                                    </>
                                ) : (
                                    <Button isSecondary isLoading={showHook.isPending} onClick={() => showHook.mutate(false)}>
                                        {t('hook_show')}
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                </Card>
            )}
            {code.history.length > 0 && (
                <Card className='appsx-card'>
                    <h2 className='appsx-title'>{t('history')}</h2>
                    <ul className='appsx-list'>
                        {code.history.map((one, i) => (
                            <li key={`${one.commit}${one.time}`} className='appsx-row'>
                                <div className='appsx-grow'>
                                    <p className='appsx-break'>
                                        <bdi>{one.message}</bdi>
                                    </p>
                                    <p className='appsx-quiet'>
                                        <bdi className='appsx-mono'>{one.commit.slice(0, 7)}</bdi> <bdi>{one.author}</bdi> <bdi>{when(one.time, locale)}</bdi>
                                    </p>
                                </div>
                                {i === 0 ? (
                                    <span className='appsx-quiet'>{t('current')}</span>
                                ) : (
                                    can.code && (
                                        <Button isSecondary isLoading={look.isPending && look.variables === one.commit} disabled={running || look.isPending} onClick={() => look.mutate(one.commit)}>
                                            {t('go_back')}
                                        </Button>
                                    )
                                )}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            {!can.code && !code.history.length && <Card className='appsx-card'>{t('no_code_right')}</Card>}

            <Dialog open={!!preview} onClose={() => setPreview(null)} title={t('preview')}>
                {preview && (
                    <div ref={mark} className='appsx-preview' dir={locale.startsWith('ar') ? 'rtl' : undefined}>
                        <p>
                            <bdi className='appsx-mono'>{preview.commit.slice(0, 7)}</bdi> <bdi>{preview.message}</bdi>
                        </p>
                        {changed === 0 && preview.kept.length === 0 ? (
                            <p>{t('same_files')}</p>
                        ) : (
                            <p className='appsx-quiet'>{t('counts', preview.counts)}</p>
                        )}
                        {(['added', 'changed', 'removed'] as const).map(
                            (kind) =>
                                preview[kind].length > 0 && (
                                    <details key={kind} className='appsx-details' open={changed <= 20}>
                                        <summary>{t(`files.${kind}`, { count: preview.counts[kind] })}</summary>
                                        <ul className='appsx-paths' dir='ltr'>
                                            {preview[kind].map((path) => (
                                                <li key={path}>{path}</li>
                                            ))}
                                        </ul>
                                    </details>
                                )
                        )}
                        {preview.kept.length > 0 && (
                            <div className='appsx-note appsx-note-warn' role='group' aria-label={t('yours')}>
                                <h3 className='appsx-title'>{t('yours')}</h3>
                                <p className='appsx-help'>{t('yours_help')}</p>
                                {preview.kept.map((one) => (
                                    <label key={one.path} className='appsx-check'>
                                        <input
                                            type='checkbox'
                                            disabled={one.why === 'large'}
                                            checked={theirs.includes(one.path)}
                                            onChange={(event) => setTheirs(event.target.checked ? [...theirs, one.path] : theirs.filter((path) => path !== one.path))}
                                        />
                                        <span>
                                            <bdi className='appsx-mono'>{one.path}</bdi> <span className='appsx-quiet'>{t(`kept.${one.why}`)}</span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        )}
                        {canRestart && <Switch label={data.state === 'offline' ? t('start_after') : t('restart_after')} checked={restart} onChange={setRestart} />}
                        <Dialog.Footer>
                            <Button isSecondary onClick={() => setPreview(null)}>
                                {t('cancel')}
                            </Button>
                            <Button isLoading={get.isPending} onClick={() => get.mutate()}>
                                {t('bring')}
                            </Button>
                        </Dialog.Footer>
                    </div>
                )}
            </Dialog>
            <Dialog.Confirm open={forget} onClose={() => setForget(false)} title={t('disconnect')} confirm={t('disconnect')} pending={remove.isPending} onConfirmed={() => remove.mutate()}>
                <span ref={mark} className='appsx-ask'>{t('disconnect_about')}</span>
            </Dialog.Confirm>
        </div>
    );
}
