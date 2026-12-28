import { Button, Dialog, httpErrorToHuman, Spinner, toast } from '@pterodactyl/sdk';
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { type ReactNode, useEffect, useState } from 'react';
import { type Asked, doStep, getStep, type Step, type Steps, type Waiting } from './api';
import { useWords } from './words';

export const tones: Record<string, string> = { waiting: 'wait', running: 'busy', undoing: 'busy', done: 'good', failed: 'bad', refused: 'quiet', expired: 'quiet', stopped: 'quiet', undone: 'quiet' };

export function useWhen() {
    const { locale } = useWords();
    return (at: string | null) => (at ? new Date(at).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' }) : '');
}

export function Problem({ error, again }: { error: unknown; again: () => void }) {
    const { t } = useWords();
    return (
        <div className='aiax-problem' role='alert'>
            <p>{httpErrorToHuman(error)}</p>
            <Button isSecondary onClick={again}>{t('again')}</Button>
        </div>
    );
}

/** What a step was asked to do, field by field, exactly as it would happen. */
function Fields({ asked }: { asked: Asked[] }) {
    if (!asked.length) return null;
    return (
        <dl className='aiax-fields'>
            {asked.map((one) => (
                <div key={one.name}>
                    <dt dir='ltr'>{one.name}</dt>
                    <dd dir='ltr'><pre>{one.value}</pre></dd>
                </div>
            ))}
        </dl>
    );
}

function Left({ until }: { until: string }) {
    const { t } = useWords();
    const [now, setNow] = useState(Date.now());
    useEffect(() => {
        const clock = setInterval(() => setNow(Date.now()), 5000);
        return () => clearInterval(clock);
    }, []);
    return <>{t('left', { count: Math.max(1, Math.ceil((Date.parse(until) - now) / 60_000)) })}</>;
}

/** Steps that wait for this person. Nothing here is pressed ahead of time, and the two buttons never change places. */
export function WaitingSteps({ all, changed }: { all: Waiting[]; changed: () => void }) {
    const { t } = useWords();
    const act = useMutation({
        mutationFn: ({ step, what }: { step: Step; what: 'press' | 'refuse' }) => doStep(step, what),
        onSuccess: (step, { what }) => {
            if (what === 'press') toast[step.state === 'done' ? 'success' : 'error'](t(step.state === 'done' ? 'pressed' : 'pressed_failed', { step: step.title }));
        },
        onError: (problem) => toast.error(httpErrorToHuman(problem)),
        onSettled: changed,
    });
    if (!all.length) return null;
    return (
        <section className='aiax-box aiax-waits' aria-live='polite'>
            <header>
                <h2>{t('waiting', { count: all.length })}</h2>
                <p className='aiax-quiet'>{t('waiting_about')}</p>
            </header>
            <ul>
                {all.map((step) => {
                    const busy = act.isPending && act.variables.step.id === step.id;
                    return (
                        <li key={step.id}>
                            <div className='aiax-head'>
                                <h3>{step.title}</h3>
                                <p className='aiax-quiet'>
                                    <bdi>{step.program}</bdi>{step.server && <>, <bdi>{step.server.name}</bdi></>}{step.waits_until && <>. <Left until={step.waits_until} /></>}
                                </p>
                            </div>
                            <Fields asked={step.asked} />
                            <div className='aiax-ends'>
                                <Button isSecondary disabled={act.isPending} onClick={() => act.mutate({ step, what: 'refuse' })}>{t('refuse')}</Button>
                                <Button color='red' isLoading={busy && act.variables.what === 'press'} disabled={act.isPending} onClick={() => act.mutate({ step, what: 'press' })}>{t('press')}</Button>
                            </div>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function Detail({ id }: { id: string }) {
    const { t } = useWords();
    const { data, error, refetch } = useQuery({ queryKey: ['aiaccess', 'step', id], queryFn: () => getStep(id), retry: false });
    if (error) return <Problem error={error} again={() => void refetch()} />;
    if (!data) return <Spinner />;
    return (
        <div className='aiax-detail'>
            <Fields asked={data.asked} />
            <pre dir='ltr'>{data.answer ?? t('no_answer')}</pre>
        </div>
    );
}

/** The list of steps, newest first. `all` shows whose they are. */
export function StepList({ name, load, all = false, own = true, children }: { name: string[]; load: (before?: string) => Promise<Steps>; all?: boolean; own?: boolean; children?: ReactNode }) {
    const { t } = useWords();
    const when = useWhen();
    const client = useQueryClient();
    const [open, setOpen] = useState('');
    const [sure, setSure] = useState<Step | null>(null);
    const { data, error, refetch, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
        queryKey: ['aiaccess', 'steps', ...name],
        queryFn: ({ pageParam }) => load(pageParam || undefined),
        initialPageParam: '',
        getNextPageParam: (last) => (last.more ? last.steps.at(-1)?.id : undefined),
        // Live while somebody looks at it; older pages stay as they are.
        refetchInterval: (query) => (query.state.data && query.state.data.pages.length > 1 ? false : 4000),
        retry: false,
    });
    const back = useMutation({
        mutationFn: (step: Step) => doStep(step, 'back'),
        onSuccess: (step) => toast.success(t('went_back', { step: step.title })),
        onError: (problem) => toast.error(httpErrorToHuman(problem)),
        onSettled: () => {
            setSure(null);
            void client.invalidateQueries({ queryKey: ['aiaccess'] });
        },
    });
    const steps = data?.pages.flatMap((page) => page.steps) ?? [];
    return (
        <section className='aiax-box'>
            <header>
                <h2>{t('steps')}</h2>
                <p className='aiax-quiet'>{t(all ? 'steps_all_about' : 'steps_about')}</p>
                {children}
            </header>
            {error && !data ? <Problem error={error} again={() => void refetch()} /> : !data ? <Spinner centered /> : !steps.length ? <p className='aiax-empty'>{t('steps_none')}</p> : (
                <ul className='aiax-rows'>
                    {steps.map((step) => {
                        const may = own && step.mine !== false;
                        return (
                            <li key={step.id}>
                                <div className='aiax-row'>
                                    <span className='aiax-dot' data-tone={tones[step.state]} aria-hidden />
                                    <div className='aiax-what'>
                                        <p><b>{step.title}</b>{step.about && <> <bdi dir='ltr' className='aiax-about'>{step.about}</bdi></>}</p>
                                        <p className='aiax-quiet aiax-small'>
                                            {t(`state_${step.state}`)}. <bdi>{step.program}</bdi>{step.person && <>, <bdi>{step.person}</bdi></>}{step.server && <>, <bdi>{step.server.name}</bdi></>}, <time dateTime={step.at}>{when(step.at)}</time>
                                        </p>
                                    </div>
                                    {may && (
                                        <div className='aiax-acts'>
                                            <button type='button' className='aiax-link' aria-expanded={open === step.id} onClick={() => setOpen(open === step.id ? '' : step.id)}>{t(open === step.id ? 'less' : 'more')}</button>
                                            {step.back && <button type='button' className='aiax-link' disabled={back.isPending} onClick={() => setSure(step)}>{t('back')}</button>}
                                        </div>
                                    )}
                                </div>
                                {open === step.id && <Detail id={step.id} />}
                            </li>
                        );
                    })}
                </ul>
            )}
            {hasNextPage && <Button isSecondary isLoading={isFetchingNextPage} onClick={() => void fetchNextPage()}>{t('older')}</Button>}
            <Dialog.Confirm open={!!sure} onClose={() => setSure(null)} title={t('back_sure')} confirm={t('back')} pending={back.isPending} onConfirmed={() => sure && back.mutate(sure)}>
                {t('back_about', { step: `${sure?.title ?? ''} ${sure?.about ?? ''}`.trim() })}
            </Dialog.Confirm>
        </section>
    );
}

/** One line to copy, with its button beside it. */
export function Copy({ text, label }: { text: string; label: string }) {
    const { t } = useWords();
    const [done, setDone] = useState(false);
    useEffect(() => {
        if (!done) return;
        const wait = setTimeout(() => setDone(false), 2000);
        return () => clearTimeout(wait);
    }, [done]);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            setDone(true);
        } catch {
            toast.error(t('copy_failed'));
        }
    };
    return (
        <div className='aiax-copy'>
            <pre dir='ltr' tabIndex={0} aria-label={label}>{text}</pre>
            <Button isSecondary onClick={() => void copy()}><span aria-live='polite'>{t(done ? 'copied' : 'copy')}</span></Button>
        </div>
    );
}
