import { Button, Card } from '@pterodactyl/sdk';
import type { Overview } from './api';
import type { Tab } from './Page';
import { useWords } from './words';

export const when = (time: number | string, locale: string) =>
    new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(typeof time === 'number' ? time * 1000 : new Date(time));

export function Status({ data, go }: { data: Overview; go: (tab: Tab) => void }) {
    const { t, locale } = useWords();
    const state = data.state === null ? 'unknown' : data.crashing ? 'crashing' : data.state !== 'offline' ? data.state : data.health ? 'crashed' : 'offline';
    const missing = Array.isArray(data.missing) ? data.missing : [];
    const count = Array.isArray(data.missing) ? data.missing.length : data.missing;
    const last = data.code.history[0];
    const language = data.project?.language;

    return (
        <Card className='appsx-card appsx-status'>
            <p className={`appsx-state appsx-state-${state}`}>
                <span className='appsx-dot' aria-hidden='true' />
                {t(`state.${state}`)}
                {data.crashes > 0 && <span className='appsx-quiet'>{t('restarts', { count: data.crashes })}</span>}
            </p>
            <dl className='appsx-facts'>
                <div>
                    <dt>{t('language')}</dt>
                    <dd>{language ? <bdi>{`${t(`languages.${language}`)}${data.image ? ` ${data.image}` : ''}`}</bdi> : t('none_found')}</dd>
                </div>
                <div>
                    <dt>{t('start_file')}</dt>
                    <dd>{data.start?.value ? <bdi>{data.start.value}</bdi> : t('not_set')}</dd>
                </div>
                <div>
                    <dt>{t('last_deploy')}</dt>
                    <dd>
                        {last ? (
                            <>
                                <bdi className='appsx-mono'>{last.commit.slice(0, 7)}</bdi> <bdi>{when(last.time, locale)}</bdi>
                            </>
                        ) : (
                            t('never')
                        )}
                    </dd>
                </div>
            </dl>
            {data.health && (
                <div className='appsx-note appsx-note-bad' role='status'>
                    <p>{t(`why.${data.health.why}`, { what: data.health.what })}</p>
                    {data.health.line && (
                        <code className='appsx-line' dir='ltr'>
                            {data.health.line}
                        </code>
                    )}
                </div>
            )}
            {count > 0 && (
                <div className='appsx-note appsx-note-warn appsx-row'>
                    <p>
                        {t('missing', { count })} <bdi className='appsx-mono'>{missing.slice(0, 8).join(', ')}</bdi>
                    </p>
                    {data.can.settings && <Button onClick={() => go('settings')}>{t('fill_in')}</Button>}
                </div>
            )}
        </Card>
    );
}
