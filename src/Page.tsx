import { Button, Card, httpErrorToHuman, PageHeading, ServerContentBlock, Spinner } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useOverview } from './api';
import { Code } from './Code';
import { Env } from './Env';
import { Packages } from './Packages';
import { Start, Starters } from './Start';
import { Status } from './Status';
import { Progress } from './Progress';
import { useWords } from './words';

const TABS = ['code', 'settings', 'packages', 'start'] as const;
export type Tab = (typeof TABS)[number];

export default function Page() {
    const { t, silent, dir } = useWords();
    const { data, error, isPending, refetch } = useOverview();
    const [tab, setTab] = useState<Tab>('code');
    if (silent) return <ServerContentBlock title=''><Spinner size='large' centered /></ServerContentBlock>;

    const tabs = data ? TABS.filter((one) => (one === 'code' ? data.can.code || data.code.address : one === 'packages' ? data.project?.manager : data.can[one])) : [];
    const shown = tabs.includes(tab) ? tab : tabs[0];

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='appsx-page'>
                <PageHeading title={t('title')} description={t('about')} />
                {isPending ? (
                    <Card className='appsx-card appsx-loading'>
                        <Spinner centered />
                    </Card>
                ) : error || !data ? (
                    <Card className='appsx-card appsx-row'>
                        <p>{httpErrorToHuman(error)}</p>
                        <Button onClick={() => void refetch()}>{t('again')}</Button>
                    </Card>
                ) : (
                    <>
                        <Status data={data} go={setTab} />
                        {data.job && <Progress job={data.job} can={data.can} go={setTab} />}
                        {data.project?.empty && data.can.code && data.plan.starters && <Starters data={data} />}
                        {shown && (
                            <>
                                <div className='appsx-tabs' role='tablist'>
                                    {tabs.map((one) => (
                                        <button key={one} type='button' role='tab' aria-selected={shown === one} className='appsx-tab' onClick={() => setTab(one)}
                                            tabIndex={shown === one ? 0 : -1}
                                            onKeyDown={(event) => {
                                                // Arrow keys move between tabs, the other way round when written right to left.
                                                const step = (event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0) * (dir === 'rtl' ? -1 : 1);
                                                if (!step) return;
                                                event.preventDefault();
                                                const next = (tabs.indexOf(one) + step + tabs.length) % tabs.length;
                                                setTab(tabs[next] as Tab);
                                                (event.currentTarget.parentElement?.children[next] as HTMLElement | undefined)?.focus();
                                            }}
                                        >
                                            {t(`tabs.${one}`)}
                                        </button>
                                    ))}
                                </div>
                                <div role='tabpanel' className='appsx-panel' key={shown}>
                                    {shown === 'code' && <Code data={data} />}
                                    {shown === 'settings' && <Env data={data} />}
                                    {shown === 'packages' && <Packages data={data} />}
                                    {shown === 'start' && <Start data={data} />}
                                </div>
                            </>
                        )}
                    </>
                )}
            </div>
        </ServerContentBlock>
    );
}
