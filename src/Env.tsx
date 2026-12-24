import { Button, Card, http, httpErrorToHuman, Input, Spinner, toast } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import type { EnvRow, Overview } from './api';
import { useApi, useSend } from './api';
import { useWords } from './words';

export function Env({ data }: { data: Overview }) {
    const { t } = useWords();
    const { base, key } = useApi();
    const query = useQuery({ queryKey: [...key, 'env'], queryFn: async () => (await http.get<{ rows: EnvRow[]; example: boolean }>(`${base}/env`)).data, refetchOnWindowFocus: false });
    const [set, setSet] = useState<Record<string, string>>({});
    const [remove, setRemove] = useState<string[]>([]);
    const [shown, setShown] = useState<Record<string, string>>({});
    const [name, setName] = useState('');
    const save = useSend((_: void, at) => http.put(`${at}/env`, { set, remove }), () => {
        setSet({});
        setRemove([]);
        setShown({});
        toast.success(t('saved'));
    });
    const reveal = async (row: string) => {
        try {
            const { value } = (await http.post<{ value: string }>(`${base}/env/reveal`, { name: row })).data;
            setShown((now) => ({ ...now, [row]: value }));
        } catch (error) {
            toast.error(httpErrorToHuman(error));
        }
    };

    if (query.isPending) return <Spinner centered />;
    if (query.error) return <Card className='appsx-card'>{httpErrorToHuman(query.error)}</Card>;
    const rows: EnvRow[] = [
        ...query.data.rows,
        ...Object.keys(set)
            .filter((added) => !query.data.rows.some((row) => row.name === added))
            .map((added) => ({ name: added, secret: false, there: false, set: false, value: '', expected: false, example: '' })),
    ].filter((row) => !remove.includes(row.name));
    const dirty = Object.keys(set).length > 0 || remove.length > 0;

    return (
        <Card className='appsx-card'>
            <h2 className='appsx-title'>{t('env_title')}</h2>
            <p className='appsx-quiet'>{t(query.data.example ? 'env_about_example' : 'env_about')}</p>
            <form
                className='appsx-stack'
                onSubmit={(event) => {
                    event.preventDefault();
                    save.mutate();
                }}
            >
                {rows.map((row) => {
                    const value = set[row.name] ?? shown[row.name] ?? row.value ?? '';
                    const missing = row.expected && !row.set && !(row.name in set);
                    return (
                        <div key={row.name} className={`appsx-env${missing ? ' appsx-env-missing' : ''}`}>
                            <label className='appsx-env-name appsx-mono' htmlFor={`appsx-env-${row.name}`}>
                                <bdi>{row.name}</bdi>
                                {missing && <span className='appsx-missing'>{t('empty_value')}</span>}
                            </label>
                            <Input
                                id={`appsx-env-${row.name}`}
                                dir='ltr'
                                autoComplete='off'
                                type={row.secret && shown[row.name] === undefined ? 'password' : 'text'}
                                value={value}
                                placeholder={row.secret && row.set ? t('stored') : row.example}
                                onChange={(event) => setSet({ ...set, [row.name]: event.target.value })}
                            />
                            <div className='appsx-env-actions'>
                                {row.secret && row.set && data.can.secrets && (
                                    <Button
                                        isSecondary
                                        onClick={() => {
                                            if (shown[row.name] === undefined) void reveal(row.name);
                                            else setShown(({ [row.name]: _, ...rest }) => rest);
                                        }}
                                    >
                                        {t(shown[row.name] === undefined ? 'show' : 'hide')}
                                    </Button>
                                )}
                                <Button
                                    isSecondary
                                    color='red'
                                    aria-label={`${t('remove')} ${row.name}`}
                                    onClick={() => {
                                        if (row.there) setRemove([...remove, row.name]);
                                        setSet(({ [row.name]: _, ...rest }) => rest);
                                    }}
                                >
                                    {t('remove')}
                                </Button>
                            </div>
                        </div>
                    );
                })}
                {!rows.length && <p>{t('env_none')}</p>}
                <div className='appsx-add'>
                    <Input dir='ltr' aria-label={t('new_name')} placeholder={t('new_name')} value={name} onChange={(event) => setName(event.target.value.replace(/[^A-Za-z0-9_.]/g, ''))} />
                    <Button
                        isSecondary
                        disabled={!/^[A-Za-z_]/.test(name)}
                        onClick={() => {
                            setSet({ ...set, [name]: set[name] ?? '' });
                            setRemove(remove.filter((one) => one !== name));
                            setName('');
                        }}
                    >
                        {t('add')}
                    </Button>
                </div>
                <div className='appsx-actions'>
                    <Button type='submit' disabled={!dirty} isLoading={save.isPending}>
                        {t('save')}
                    </Button>
                    {dirty && (
                        <Button
                            isSecondary
                            onClick={() => {
                                setSet({});
                                setRemove([]);
                            }}
                        >
                            {t('undo')}
                        </Button>
                    )}
                </div>
            </form>
        </Card>
    );
}
