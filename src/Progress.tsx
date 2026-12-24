import { Button, Card, http } from '@pterodactyl/sdk';
import type { Overview } from './api';
import { useSend } from './api';
import { when } from './Status';
import { useWords } from './words';

export function Progress({ job, can, go }: { job: NonNullable<Overview['job']>; can: Overview['can']; go: (tab: 'settings' | 'start') => void }) {
    const { t, locale } = useWords();
    const stop = useSend((_: void, base) => http.post(`${base}/job/stop`));
    const running = job.state === 'running';
    const result = job.result;
    const may = job.kind === 'package' || job.kind === 'install' || job.kind === 'audit' ? can.packages : can.code;
    const missing = result?.missing ?? [];

    return (
        <Card className={`appsx-card appsx-job appsx-job-${job.state}`} aria-live='polite'>
            <div className='appsx-row'>
                <h2 className='appsx-title'>
                    {t(`job.${job.kind}`)} {job.label && (job.kind === 'starter' ? <bdi>{t(`starter.${job.label}`)}</bdi> : <bdi className='appsx-mono'>{job.label}</bdi>)}
                </h2>
                {running && may ? (
                    <Button isSecondary color='red' isLoading={stop.isPending} onClick={() => stop.mutate()}>
                        {t('stop_job')}
                    </Button>
                ) : (
                    <bdi className='appsx-quiet'>{when(job.at, locale)}</bdi>
                )}
            </div>
            {job.kind === 'starter' && job.state === 'done' && (
                <div className={`appsx-row appsx-outcome ${missing.length ? 'appsx-note appsx-note-warn' : ''}`}>
                    <p className='appsx-grow'>
                        {missing.length
                            ? t('online.missing', { names: missing.join(', ') })
                            : job.steps.at(-1)?.state === 'done'
                              ? t(result?.site ? 'online.site' : 'online.bot')
                              : t('online.choose', { file: result?.file ?? '' })}
                    </p>
                    {missing.length > 0 && can.settings && <Button onClick={() => go('settings')}>{t('fill_in')}</Button>}
                </div>
            )}
            <ol className='appsx-steps'>
                {job.steps.map((step) => (
                    <li key={step.key} className={`appsx-step appsx-step-${step.state}`}>
                        <span className='appsx-dot' aria-hidden='true' />
                        <span>{t(`steps.${step.key}`)}</span>
                        <span className='appsx-quiet'>{t(`step.${step.state}`)}</span>
                    </li>
                ))}
            </ol>
            {job.problem && (
                <div className='appsx-note appsx-note-bad' role='alert'>
                    <p>{t(`problem.${job.problem.key}`, job.problem.values)}</p>
                    {job.problem.values.line && (
                        <code className='appsx-line' dir='ltr'>
                            {job.problem.values.line}
                        </code>
                    )}
                </div>
            )}
            {result?.same && <p>{t('nothing_new')}</p>}
            {result && result.added !== undefined && (
                <p className='appsx-quiet'>
                    {t('counts', { added: result.added, changed: result.changed ?? 0, removed: result.removed ?? 0 })}
                    {!!result.kept?.length && ` ${t('kept_count', { count: result.kept.length })}`}
                    {result.copy && (
                        <>
                            {' '}
                            {t('copy_at')} <bdi className='appsx-mono'>{result.copy}</bdi>
                        </>
                    )}
                </p>
            )}
            {result?.audit !== undefined &&
                (result.audit === null ? (
                    <p>{t('audit_unread')}</p>
                ) : result.audit.total === 0 ? (
                    <p>{t('audit_none')}</p>
                ) : (
                    <ul className='appsx-list'>
                        <li>{t('audit_found', { count: result.audit.total })}</li>
                        {result.audit.found.map((one, i) => (
                            <li key={i}>
                                <bdi className='appsx-mono'>{one.name}</bdi> <span className='appsx-quiet'>{one.level}</span> <bdi>{one.title}</bdi>
                            </li>
                        ))}
                    </ul>
                ))}
            {job.output.length > 0 && (
                <details className='appsx-details' open={job.state === 'failed'}>
                    <summary>{t('output')}</summary>
                    <pre dir='ltr'>{job.output.join('\n')}</pre>
                </details>
            )}
        </Card>
    );
}
