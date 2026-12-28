import { Button, Dialog, httpErrorToHuman, PageContentBlock, PageHeading, Spinner, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { type Account as State, type Connection, endConnection, getAccount, getSteps, isFound } from './api';
import Choose from './Choose';
import { Copy, Problem, StepList, useWhen, WaitingSteps } from './parts';
import { useWords } from './words';

export default function Account() {
    const { t, dir, ready } = useWords();
    const client = useQueryClient();
    const { data, error, refetch } = useQuery({ queryKey: ['aiaccess', 'account'], queryFn: getAccount, retry: false, refetchInterval: 4000 });
    return (
        <PageContentBlock title={ready ? t('title') : ''}>
            <div className='aiax-page' dir={dir}>
                {ready && <PageHeading title={t('title')} description={t('about')} />}
                {!ready || (!data && !error) ? <Spinner centered /> : !data ? <Problem error={error} again={() => void refetch()} /> : (
                    <>
                        <WaitingSteps all={data.waiting} changed={() => void client.invalidateQueries({ queryKey: ['aiaccess'] })} />
                        {data.lets ? <Connect account={data} /> : <section className='aiax-box'><p>{t(`closed_${data.why ?? 'off'}`)}</p></section>}
                        <Connections account={data} />
                        <StepList name={['mine']} load={getSteps} />
                    </>
                )}
            </div>
        </PageContentBlock>
    );
}

const ways = ['claude', 'other', 'key'] as const;

function Connect({ account }: { account: State }) {
    const { t } = useWords();
    const [way, setWay] = useState<(typeof ways)[number]>('claude');
    const [key, setKey] = useState(false);
    const { data: found = true } = useQuery({ queryKey: ['aiaccess', 'found'], queryFn: () => isFound(new URL(account.address).origin), staleTime: Infinity, retry: false });
    // Where the web server closes /.well-known, the program is told where the sign-in is. Claude Code takes that only with https.
    const told = !found && account.metadata.startsWith('https:');
    const line = !told
        ? `claude mcp add --transport http ${account.name} ${account.address}`
        : `claude mcp add-json ${account.name} '${JSON.stringify({ type: 'http', url: account.address, oauth: { authServerMetadataUrl: account.metadata } })}'`;
    return (
        <section className='aiax-box'>
            <header>
                <h2>{t('connect')}</h2>
                <p className='aiax-quiet'>{t('connect_about')}</p>
            </header>
            <div className='aiax-tabs' role='tablist' aria-label={t('connect')}>
                {ways.filter((one) => one !== 'key' || account.keys).map((one) => (
                    <button key={one} type='button' role='tab' aria-selected={way === one} onClick={() => setWay(one)}>{t(`way_${one}`)}</button>
                ))}
            </div>
            {way === 'claude' ? (
                <ol className='aiax-steps'>
                    <li><p>{t('claude_1')}</p><Copy text={line} label={t('claude')} />{!found && <p className='aiax-quiet aiax-small'>{t(told ? 'claude_windows' : 'other_3_hidden')}</p>}</li>
                    <li><p>{t('claude_2')} <code dir='ltr'>/mcp</code></p></li>
                    <li><p>{t('claude_3')}</p></li>
                </ol>
            ) : way === 'other' ? (
                <ol className='aiax-steps'>
                    <li><p>{t('other_1')}</p><Copy text={account.address} label={t('address')} /></li>
                    <li><p>{t('other_2')}</p></li>
                    <li><p>{t(found ? 'other_3' : 'other_3_hidden')}</p></li>
                </ol>
            ) : (
                <div className='aiax-steps'>
                    <p>{t('key_why')}</p>
                    <Button onClick={() => setKey(true)}>{t('key_make')}</Button>
                </div>
            )}
            {key && <Choose account={account} onClose={() => setKey(false)} />}
        </section>
    );
}

function Connections({ account }: { account: State }) {
    const { t } = useWords();
    const when = useWhen();
    const client = useQueryClient();
    const [change, setChange] = useState<Connection | null>(null);
    const [stop, setStop] = useState<Connection | null>(null);
    const end = useMutation({
        mutationFn: (one: Connection) => endConnection(one.id),
        onSuccess: (one) => toast.success(t('ended', { name: one.name })),
        onError: (problem) => toast.error(httpErrorToHuman(problem)),
        onSettled: () => {
            setStop(null);
            void client.invalidateQueries({ queryKey: ['aiaccess'] });
        },
    });
    const open = account.connections.filter((one) => one.state === 'open');
    const over = account.connections.filter((one) => one.state !== 'open');
    const level = (one: Connection) => account.levels.find((other) => other.id === one.level)?.name ?? t(`level_${one.level}`);
    return (
        <section className='aiax-box'>
            <header>
                <h2>{t('connections')}</h2>
                {!open.length && <p className='aiax-quiet'>{t('connections_none')}</p>}
            </header>
            {open.length > 0 && (
                <ul className='aiax-rows'>
                    {open.map((one) => (
                        <li key={one.id}>
                            <div className='aiax-row'>
                                <span className='aiax-dot' data-tone='good' aria-hidden />
                                <div className='aiax-what'>
                                    <p><b><bdi>{one.name}</bdi></b> <span className='aiax-quiet'>{one.kind === 'key' ? t('kind_key') : one.host ? <bdi>{one.host}</bdi> : t('kind_unknown')}</span></p>
                                    <p className='aiax-quiet aiax-small'>
                                        {level(one)}, {one.servers ? one.servers.length > 3 ? t('servers_count', { count: one.servers.length }) : one.servers.map((server, at) => <span key={server.uuid}>{at > 0 && ', '}<bdi>{server.name}</bdi></span>) : t('all_servers')}
                                        {one.lifted && <>. {t(one.shell ? 'shell_on' : 'lifted_on')}</>}
                                    </p>
                                    <p className='aiax-quiet aiax-small'>{one.used_at ? t('used', { when: when(one.used_at) }) : t('unused')}. {one.ends_at && t('until', { when: when(one.ends_at) })}</p>
                                </div>
                                <div className='aiax-acts'>
                                    {account.lets && <button type='button' className='aiax-link' onClick={() => setChange(one)}>{t('change')}</button>}
                                    <Button size='small' color='red' isSecondary onClick={() => setStop(one)}>{t('stop')}</Button>
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {over.length > 0 && (
                <details>
                    <summary>{t('connections_over', { count: over.length })}</summary>
                    <ul className='aiax-rows'>
                        {over.map((one) => (
                            <li key={one.id}>
                                <div className='aiax-row'>
                                    <span className='aiax-dot' data-tone='quiet' aria-hidden />
                                    <div className='aiax-what'><p><bdi>{one.name}</bdi> <span className='aiax-quiet'>{t(`why_${one.why ?? 'person'}`)}</span></p></div>
                                </div>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {change && <Choose account={account} connection={change} onClose={() => setChange(null)} />}
            <Dialog.Confirm open={!!stop} onClose={() => setStop(null)} title={t('stop_sure', { name: stop?.name ?? '' })} confirm={t('stop')} pending={end.isPending} onConfirmed={() => stop && end.mutate(stop)}>
                {t('stop_about')}
            </Dialog.Confirm>
        </section>
    );
}
