import { Button, Card, Dialog, http, Input } from '@pterodactyl/sdk';
import { useState } from 'react';
import type { Overview } from './api';
import { useSend } from './api';
import { useWords } from './words';
import { mark } from './mark';

export function Packages({ data }: { data: Overview }) {
    const { t } = useWords();
    const [name, setName] = useState('');
    const [version, setVersion] = useState('');
    const [gone, setGone] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const project = data.project;
    const change = useSend((value: { action: 'add' | 'remove' | 'update'; name: string; version?: string }, base) => http.post(`${base}/packages`, value), () => {
        setName('');
        setVersion('');
        setGone(null);
    });
    const install = useSend((_: void, base) => http.post(`${base}/packages/install`));
    const audit = useSend((_: void, base) => http.post(`${base}/packages/audit`));
    if (!project) return null;
    const may = data.can.packages && data.plan.packages;
    const busy = data.job?.state === 'running' || change.isPending || install.isPending || audit.isPending;
    const list = project.packages.filter((one) => one.name.toLowerCase().includes(search.toLowerCase()));

    return (
        <Card className='appsx-card'>
            <div className='appsx-row'>
                <h2 className='appsx-title'>
                    {t('tabs.packages')} <bdi className='appsx-quiet'>{project.manager}</bdi>
                </h2>
                {may && (
                    <div className='appsx-actions'>
                        <Button isSecondary disabled={busy} onClick={() => install.mutate()}>
                            {t('install_all')}
                        </Button>
                        {['npm', 'pnpm', 'composer'].includes(project.manager ?? '') && (
                            <Button isSecondary disabled={busy} onClick={() => audit.mutate()}>
                                {t('audit')}
                            </Button>
                        )}
                    </div>
                )}
            </div>
            <p className='appsx-quiet'>{may ? t(data.state === 'offline' ? 'packages_about_off' : 'packages_about') : t(data.plan.packages ? 'packages_no_right' : 'packages_no_plan')}</p>
            {may && (
                <form
                    className='appsx-add'
                    onSubmit={(event) => {
                        event.preventDefault();
                        change.mutate({ action: 'add', name: name.trim(), version: version.trim() });
                    }}
                >
                    <Input dir='ltr' required aria-label={t('package_name')} placeholder={t('package_name')} value={name} onChange={(event) => setName(event.target.value)} />
                    <Input dir='ltr' aria-label={t('version')} placeholder={t('version')} value={version} onChange={(event) => setVersion(event.target.value)} />
                    <Button type='submit' disabled={busy || !name.trim()}>
                        {t('add')}
                    </Button>
                </form>
            )}
            {project.packages.length > 10 && <Input aria-label={t('search')} placeholder={t('search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
            <ul className='appsx-list appsx-packages'>
                {list.map((one) => (
                    <li key={one.name} className='appsx-row'>
                        <div className='appsx-grow'>
                            <bdi className='appsx-mono appsx-break'>{one.name}</bdi>
                            <p className='appsx-quiet'>
                                <bdi>{one.has ?? t('not_installed')}</bdi> {one.wanted && <bdi className='appsx-mono'>{one.wanted}</bdi>}
                            </p>
                        </div>
                        {may && (
                            <div className='appsx-actions'>
                                <Button isSecondary disabled={busy} aria-label={`${t('update')} ${one.name}`} onClick={() => change.mutate({ action: 'update', name: one.name })}>
                                    {t('update')}
                                </Button>
                                <Button isSecondary color='red' disabled={busy} aria-label={`${t('remove')} ${one.name}`} onClick={() => setGone(one.name)}>
                                    {t('remove')}
                                </Button>
                            </div>
                        )}
                    </li>
                ))}
                {!list.length && <li>{t('no_packages')}</li>}
            </ul>
            <Dialog.Confirm open={!!gone} onClose={() => setGone(null)} title={t('remove')} confirm={t('remove')} pending={change.isPending} onConfirmed={() => gone && change.mutate({ action: 'remove', name: gone })}>
                <span ref={mark} className='appsx-ask'>{t('remove_package', { name: gone ?? '' })}</span>
            </Dialog.Confirm>
        </Card>
    );
}
