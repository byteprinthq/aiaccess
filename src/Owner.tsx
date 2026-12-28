import { Button, Dialog, httpErrorToHuman, Input, PageContentBlock, PageHeading, Select, Spinner, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { type FormEvent, type ReactNode, useId, useState } from 'react';
import { endAll, endOne, findPeople, getAllSteps, getOwner, isFound, type Owner as State, saveOwner, type Settings } from './api';
import { Copy, Problem, StepList, useWhen, WaitingSteps } from './parts';
import { useWords } from './words';

const KEY = ['aiaccess', 'owner'];
const nginx = 'location ^~ /.well-known/ {\n    try_files $uri /index.php?$query_string;\n}';

export default function Owner() {
    const { t, dir, ready } = useWords();
    const client = useQueryClient();
    const { data, error, refetch } = useQuery({ queryKey: KEY, queryFn: getOwner, retry: false, refetchInterval: 10_000 });
    const [person, setPerson] = useState('');
    return (
        <PageContentBlock title={ready ? t('title') : ''}>
            <div className='aiax-page' dir={dir}>
                {ready && <PageHeading title={t('title')} description={t('owner_about')} />}
                {!ready || (!data && !error) ? <Spinner centered /> : !data ? <Problem error={error} again={() => void refetch()} /> : (
                    <>
                        <WaitingSteps all={data.waiting} changed={() => void client.invalidateQueries({ queryKey: ['aiaccess'] })} />
                        <Form state={data} />
                        <Everybody state={data} />
                        <StepList key={person} name={['all', person]} load={(before) => getAllSteps(before, person)} all own={false}>
                            <Search done={setPerson} />
                        </StepList>
                    </>
                )}
            </div>
        </PageContentBlock>
    );
}

function Search({ done }: { done: (name: string) => void }) {
    const { t } = useWords();
    const [name, setName] = useState('');
    return (
        <form className='aiax-search' onSubmit={(event) => { event.preventDefault(); done(name.trim()); }}>
            <Input aria-label={t('person')} placeholder={t('person')} value={name} onChange={(event) => setName(event.target.value)} />
            <Button type='submit' isSecondary>{t('show')}</Button>
        </form>
    );
}

function Row({ label, about, children }: { label: string; about?: string; children: ReactNode }) {
    return <label className='aiax-switch'><span><b>{label}</b>{about && <small>{about}</small>}</span>{children}</label>;
}

function Form({ state }: { state: State }) {
    const { t } = useWords();
    const id = useId();
    const client = useQueryClient();
    const [now, setNow] = useState<Settings>(state.settings);
    const [patterns, setPatterns] = useState(state.settings.patterns.join('\n'));
    const [people, setPeople] = useState(state.people);
    const [find, setFind] = useState('');
    const { data: found = true } = useQuery({ queryKey: ['aiaccess', 'found', state.settings.on], queryFn: () => isFound(state.root), enabled: state.settings.on, retry: false });
    const { data: offers = [] } = useQuery({ queryKey: ['aiaccess', 'people', find], queryFn: () => findPeople(find), enabled: find.trim().length > 1, retry: false });
    const put = <K extends keyof Settings>(name: K, value: Settings[K]) => setNow((old) => ({ ...old, [name]: value }));
    const save = useMutation({
        mutationFn: () => saveOwner({ ...now, people: people.map((one) => one.uuid), patterns: patterns.split('\n').map((one) => one.trim()).filter(Boolean) }),
        onSuccess: (data) => {
            client.setQueryData(KEY, data);
            setNow(data.settings);
            toast.success(t('saved'));
        },
        onError: (problem) => toast.error(httpErrorToHuman(problem)),
    });
    const send = (event: FormEvent) => {
        event.preventDefault();
        save.mutate();
    };
    const number = (name: 'per_minute' | 'at_once' | 'whole' | 'connections' | 'days' | 'keep') => (
        <div className='aiax-field' key={name}>
            <label htmlFor={`${id}-${name}`}>{t(`set_${name}`)}</label>
            <Input id={`${id}-${name}`} type='number' min={state.between[name]![0]} max={state.between[name]![1]} value={now[name]} onChange={(event) => put(name, Number(event.target.value))} />
        </div>
    );
    return (
        <form className='aiax-box aiax-form' onSubmit={send}>
            <Row label={t('set_on')} about={t(state.usable ? 'set_on_about' : 'set_on_http')}>
                <Switch checked={now.on} disabled={!state.usable && !now.on} onChange={(on) => put('on', on)} aria-label={t('set_on')} />
            </Row>
            {state.settings.on && !found && (
                <div className='aiax-mind'>
                    <p>{t('hidden')}</p>
                    <Copy text={nginx} label='nginx' />
                    <p className='aiax-quiet aiax-small'>{t('hidden_else')}</p>
                </div>
            )}
            <div className='aiax-two'>
                <div className='aiax-field'>
                    <label htmlFor={`${id}-level`}>{t('set_level')}</label>
                    <Select id={`${id}-level`} value={now.level} onChange={(value) => put('level', String(value))} options={state.levels.filter((one) => one.id !== 'panel').map((one) => ({ value: one.id, label: one.name }))} />
                    <p className='aiax-quiet aiax-small'>{state.levels.find((one) => one.id === now.level)?.about}</p>
                </div>
                <div className='aiax-field'>
                    <label htmlFor={`${id}-who`}>{t('set_who')}</label>
                    <Select id={`${id}-who`} value={now.who} onChange={(value) => put('who', String(value))} options={['all', 'admins', 'list'].map((one) => ({ value: one, label: t(`who_${one}`) }))} />
                </div>
            </div>
            {now.who === 'list' && (
                <div className='aiax-field'>
                    <label htmlFor={`${id}-find`}>{t('who_find')}</label>
                    <Input id={`${id}-find`} value={find} onChange={(event) => setFind(event.target.value)} autoComplete='off' />
                    {offers.filter((one) => !people.some((other) => other.uuid === one.uuid)).length > 0 && (
                        <div className='aiax-offers'>
                            {offers.filter((one) => !people.some((other) => other.uuid === one.uuid)).map((one) => <button key={one.uuid} type='button' className='aiax-link' onClick={() => { setPeople([...people, one]); setFind(''); }}><bdi>{one.username}</bdi></button>)}
                        </div>
                    )}
                    <ul className='aiax-people'>
                        {people.map((one) => <li key={one.uuid}><bdi>{one.username}</bdi><button type='button' className='aiax-link' onClick={() => setPeople(people.filter((other) => other.uuid !== one.uuid))}>{t('take_out')}</button></li>)}
                    </ul>
                </div>
            )}
            <Row label={t('set_panel')} about={t('set_panel_about')}>
                <Switch checked={now.panel} disabled={now.level !== 'everything'} onChange={(on) => put('panel', on)} aria-label={t('set_panel')} />
            </Row>
            <Row label={t('set_keys')} about={t('set_keys_about')}><Switch checked={now.keys} onChange={(on) => put('keys', on)} aria-label={t('set_keys')} /></Row>
            <Row label={t('set_register')} about={t('set_register_about')}><Switch checked={now.register} onChange={(on) => put('register', on)} aria-label={t('set_register')} /></Row>
            <details>
                <summary>{t('limits')}</summary>
                <div className='aiax-two'>{(['per_minute', 'at_once', 'whole', 'connections', 'days', 'keep'] as const).map(number)}</div>
            </details>
            <div className='aiax-field'>
                <label htmlFor={`${id}-patterns`}>{t('set_patterns')}</label>
                <TextArea id={`${id}-patterns`} dir='ltr' rows={3} value={patterns} onChange={(event) => setPatterns(event.target.value)} />
                <p className='aiax-quiet aiax-small'>{t('set_patterns_about')}</p>
            </div>
            <div className='aiax-ends'><Button type='submit' isLoading={save.isPending}>{t('save')}</Button></div>
        </form>
    );
}

function Everybody({ state }: { state: State }) {
    const { t } = useWords();
    const when = useWhen();
    const client = useQueryClient();
    const [sure, setSure] = useState(false);
    const done = (data: State) => client.setQueryData(KEY, data);
    const failed = (problem: unknown) => void toast.error(httpErrorToHuman(problem));
    const all = useMutation({ mutationFn: endAll, onSuccess: (data) => { done(data); toast.success(t('all_ended')); }, onError: failed, onSettled: () => setSure(false) });
    const one = useMutation({ mutationFn: endOne, onSuccess: done, onError: failed });
    const name = (level: string) => state.levels.find((other) => other.id === level)?.name ?? level;
    return (
        <section className='aiax-box'>
            <header className='aiax-with'>
                <div><h2>{t('everybody')}</h2><p className='aiax-quiet'>{state.count ? t('everybody_count', { count: state.count }) : t('everybody_none')}</p></div>
                {state.count > 0 && <Button color='red' onClick={() => setSure(true)}>{t('end_all')}</Button>}
            </header>
            {state.connections.length > 0 && (
                <ul className='aiax-rows'>
                    {state.connections.map((row) => (
                        <li key={row.id}>
                            <div className='aiax-row'>
                                <span className='aiax-dot' data-tone='good' aria-hidden />
                                <div className='aiax-what'>
                                    <p><b><bdi>{row.person}</bdi></b> <bdi>{row.name}</bdi></p>
                                    <p className='aiax-quiet aiax-small'>{name(row.level)}. {row.used_at ? t('used', { when: when(row.used_at) }) : t('unused')}</p>
                                </div>
                                <div className='aiax-acts'><button type='button' className='aiax-link' disabled={one.isPending} onClick={() => one.mutate(row.id)}>{t('stop')}</button></div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            <Dialog.Confirm open={sure} onClose={() => setSure(false)} title={t('end_all_sure')} confirm={t('end_all')} pending={all.isPending} onConfirmed={() => all.mutate()}>{t('end_all_about')}</Dialog.Confirm>
        </section>
    );
}
