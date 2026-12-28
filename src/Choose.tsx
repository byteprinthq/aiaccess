import { Button, Checkbox, Dialog, httpErrorToHuman, Input, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { type FormEvent, useId, useState } from 'react';
import { type Account, changeConnection, type Connection, makeKey } from './api';
import { Copy } from './parts';
import { useWords } from './words';

/** One choice of several, marked by its border. */
function Pick({ name, value, on, title, about, choose }: { name: string; value: string; on: boolean; title: string; about?: string; choose: (value: string) => void }) {
    return (
        <label className='aiax-pick'>
            <input type='radio' name={name} value={value} checked={on} onChange={() => choose(value)} />
            <span><b>{title}</b>{about && <small>{about}</small>}</span>
        </label>
    );
}

/** What a connection may do: for a new key, and to change one that is there. */
export default function Choose({ account, connection, onClose }: { account: Account; connection?: Connection; onClose: () => void }) {
    const { t, dir } = useWords();
    const id = useId();
    const client = useQueryClient();
    const there = account.levels.some((one) => one.id === connection?.level);
    const [name, setName] = useState(connection?.name ?? '');
    const [level, setLevel] = useState(connection ? (there ? connection.level : account.highest) : 'look');
    const [all, setAll] = useState(connection ? connection.servers === null : account.servers.length === 0);
    const [servers, setServers] = useState<string[]>(connection?.servers?.map((one) => one.uuid) ?? []);
    const [off, setOff] = useState<string[]>(connection?.off ?? []);
    const [lifted, setLifted] = useState(connection?.lifted ?? false);
    const [shell, setShell] = useState(connection?.shell ?? false);
    const [days, setDays] = useState(String(Math.min(30, account.days)));
    const [ips, setIps] = useState(connection?.ips.join('\n') ?? '');
    const [key, setKey] = useState('');
    const order = ['look', 'work', 'everything', 'panel'];
    const groups = account.groups.filter((one) => order.indexOf(one.level) <= order.indexOf(level));
    // Servers a connection was given that are not in this person's own list stay choosable.
    const list = [...account.servers, ...(connection?.servers ?? []).filter((one) => !account.servers.some((other) => other.uuid === one.uuid))];
    const save = useMutation({
        mutationFn: async () => {
            const given = { level, servers: all ? null : servers, off, lifted, shell: lifted && shell, ips: ips.split(/[\s,]+/).filter(Boolean) };
            if (connection) await changeConnection(connection.id, given);
            else setKey((await makeKey({ ...given, name, days: Number(days) })).key);
        },
        onSuccess: () => {
            void client.invalidateQueries({ queryKey: ['aiaccess'] });
            if (!connection) return;
            toast.success(t('changed'));
            onClose();
        },
        onError: (problem) => toast.error(httpErrorToHuman(problem)),
    });
    const send = (event: FormEvent) => {
        event.preventDefault();
        save.mutate();
    };
    const flip = (from: string[], one: string) => (from.includes(one) ? from.filter((other) => other !== one) : [...from, one]);
    const choices = [...new Set([1, 7, 30, 90, account.days])].filter((one) => one <= account.days).sort((a, b) => a - b);

    if (key) {
        return (
            <Dialog open onClose={onClose} title={t('key_made')} description={t('key_once')} preventExternalClose>
                <div className='aiax-form' dir={dir}>
                    <Copy text={key} label={t('key')} />
                    <p>{t('key_use')}</p>
                    <Copy text={`claude mcp add --transport http ${account.name} ${account.address} --header "Authorization: Bearer ${key}"`} label={t('claude')} />
                    <p className='aiax-quiet aiax-small'>{t('key_header')} <code dir='ltr'>Authorization: Bearer ...</code></p>
                </div>
                <Dialog.Footer><Button onClick={onClose}>{t('key_kept')}</Button></Dialog.Footer>
            </Dialog>
        );
    }
    return (
        <Dialog open onClose={onClose} title={connection ? t('change_title', { name: connection.name }) : t('key_new')} description={connection ? undefined : t('key_about')} preventExternalClose={save.isPending}>
            <form id={id} className='aiax-form' dir={dir} onSubmit={send}>
                {!connection && (
                    <div className='aiax-field'>
                        <label htmlFor={`${id}-name`}>{t('key_name')}</label>
                        <Input id={`${id}-name`} value={name} required maxLength={60} placeholder={t('key_name_like')} onChange={(event) => setName(event.target.value)} />
                    </div>
                )}
                <fieldset>
                    <legend>{t('level')}</legend>
                    {account.levels.map((one) => <Pick key={one.id} name={`${id}-level`} value={one.id} on={level === one.id} title={one.name} about={one.about} choose={setLevel} />)}
                </fieldset>
                <fieldset>
                    <legend>{t('servers')}</legend>
                    <Pick name={`${id}-which`} value='all' on={all} title={t('all_servers')} about={t('all_servers_about')} choose={() => setAll(true)} />
                    {list.length > 0 && <Pick name={`${id}-which`} value='some' on={!all} title={t('some_servers')} choose={() => setAll(false)} />}
                    {!all && (
                        <div className='aiax-ticks'>
                            {list.map((one) => (
                                <label key={one.uuid}><Checkbox checked={servers.includes(one.uuid)} onChange={() => setServers(flip(servers, one.uuid))} /><bdi>{one.name}</bdi></label>
                            ))}
                        </div>
                    )}
                </fieldset>
                <details>
                    <summary>{t('single')}</summary>
                    <div className='aiax-ticks'>
                        {groups.map((one) => (
                            <label key={one.id}><Checkbox checked={!off.includes(one.id)} onChange={() => setOff(flip(off, one.id))} /><span>{one.name}</span></label>
                        ))}
                    </div>
                </details>
                {order.indexOf(level) > 0 && (
                    <label className='aiax-switch'>
                        <span><b>{t('lifted')}</b><small>{t('lifted_about')}</small></span>
                        <Switch checked={lifted} onChange={(on) => { setLifted(on); setShell(false); }} aria-label={t('lifted')} />
                    </label>
                )}
                {order.indexOf(level) > 0 && lifted && (
                    <label className='aiax-switch'>
                        <span><b>{t('shell')}</b><small>{t('shell_about')}</small></span>
                        <Switch checked={shell} onChange={setShell} aria-label={t('shell')} />
                    </label>
                )}
                {!connection && (
                    <div className='aiax-field'>
                        <label htmlFor={`${id}-days`}>{t('ends_after')}</label>
                        <Select id={`${id}-days`} value={days} onChange={(value) => setDays(String(value))} options={choices.map((one) => ({ value: String(one), label: t('days', { count: one }) }))} />
                    </div>
                )}
                <div className='aiax-field'>
                    <label htmlFor={`${id}-ips`}>{t('ips')}</label>
                    <TextArea id={`${id}-ips`} dir='ltr' rows={2} value={ips} onChange={(event) => setIps(event.target.value)} />
                    <p className='aiax-quiet aiax-small'>{t('ips_about')}</p>
                </div>
            </form>
            <Dialog.Footer>
                <Button isSecondary disabled={save.isPending} onClick={onClose}>{t('cancel')}</Button>
                <Button type='submit' form={id} isLoading={save.isPending} disabled={!all && !servers.length}>{t(connection ? 'save' : 'key_make')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}
