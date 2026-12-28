import { http } from '@pterodactyl/sdk';

export type StepState = 'waiting' | 'running' | 'done' | 'failed' | 'refused' | 'expired' | 'stopped' | 'undone' | 'undoing';
export interface Step {
    id: string;
    tool: string;
    title: string;
    about: string;
    state: StepState;
    program: string;
    person?: string;
    mine?: boolean;
    server: { id: string; name: string } | null;
    back: boolean;
    panel: boolean;
    waits_until: string | null;
    at: string;
}
export interface Asked {
    name: string;
    value: string;
}
export type Waiting = Step & { asked: Asked[] };
export interface Connection {
    id: string;
    kind: 'sign' | 'key';
    name: string;
    host: string;
    level: string;
    servers: { uuid: string; name: string }[] | null;
    off: string[];
    lifted: boolean;
    shell: boolean;
    ips: string[];
    state: 'open' | 'ended';
    why: string | null;
    ends_at: string | null;
    used_at: string | null;
    used_ip: string | null;
    created_at: string;
    person?: string;
}
export interface Level {
    id: string;
    name: string;
    about: string;
}
export interface Account {
    on: boolean;
    lets: boolean;
    why: 'off' | 'not_you' | 'factor' | null;
    address: string;
    metadata: string;
    name: string;
    highest: string;
    keys: boolean;
    levels: Level[];
    groups: { id: string; level: string; name: string }[];
    days: number;
    servers: { uuid: string; name: string }[];
    connections: Connection[];
    waiting: Waiting[];
}
export interface Choice {
    level: string;
    servers: string[] | null;
    off: string[];
    lifted: boolean;
    shell: boolean;
    ips: string[];
}
export interface Steps {
    steps: Step[];
    more: boolean;
}
export interface Settings {
    on: boolean;
    panel: boolean;
    level: string;
    who: string;
    people: string[];
    keys: boolean;
    register: boolean;
    per_minute: number;
    at_once: number;
    whole: number;
    connections: number;
    days: number;
    keep: number;
    patterns: string[];
}
export interface Owner {
    settings: Settings;
    between: Record<string, [number, number]>;
    people: { uuid: string; username: string }[];
    levels: Level[];
    address: string;
    root: string;
    usable: boolean;
    connections: Connection[];
    count: number;
    waiting: Waiting[];
}

const mine = '/api/client/extensions/aiaccess';
const owner = '/api/admin/extensions/aiaccess';

export const getAccount = async () => (await http.get<Account>(mine)).data;
export const getServer = async (uuid: string, before?: string) => (await http.get<Steps & { waiting: Waiting[]; level: string }>(`/api/client/servers/${uuid}/extensions/aiaccess`, { params: { before } })).data;
export const getSteps = async (before?: string) => (await http.get<Steps>(`${mine}/steps`, { params: { before } })).data;
export const getStep = async (id: string) => (await http.get<Step & { asked: Asked[]; answer: string | null }>(`${mine}/steps/${id}`)).data;
/** Steps on the panel itself go the way of its administration. */
export const doStep = async (step: Step, what: 'press' | 'refuse' | 'back') => (await http.post<Step>(`${step.panel && what !== 'refuse' ? owner : mine}/steps/${step.id}/${what}`, {}, { timeout: 90_000 })).data;
export const makeKey = async (given: Choice & { name: string; days: number }) => (await http.post<{ key: string }>(`${mine}/keys`, given)).data;
export const changeConnection = async (id: string, given: Choice) => (await http.put<Connection>(`${mine}/connections/${id}`, given)).data;
export const endConnection = async (id: string) => (await http.delete<Connection>(`${mine}/connections/${id}`)).data;

export const getOwner = async () => (await http.get<Owner>(owner)).data;
export const saveOwner = async (settings: Settings) => (await http.put<Owner>(owner, settings)).data;
export const getAllSteps = async (before?: string, person?: string) => (await http.get<Steps>(`${owner}/steps`, { params: { before, person: person || undefined } })).data;
export const endAll = async () => (await http.post<Owner>(`${owner}/end`)).data;
export const endOne = async (id: string) => (await http.delete<Owner>(`${owner}/connections/${id}`)).data;
/** Users by a part of their name, from the panel's own list. */
export const findPeople = async (name: string) =>
    ((await http.get<{ data: { uuid?: string; username?: string; attributes?: { uuid: string; username: string } }[] }>('/api/admin/users', { params: { 'filter[username]': name, per_page: 8 } })).data.data ?? []).map((one) => ({ uuid: (one.attributes ?? one).uuid!, username: (one.attributes ?? one).username! }));

/**
 * Whether a program finds the sign-in by itself. Some web servers close every address that begins with a dot, and then it has to be told.
 */
export const isFound = async (root: string) => {
    try {
        const said = await fetch(`${root}/.well-known/oauth-authorization-server`, { credentials: 'omit' });
        return said.ok && ((await said.json()) as { issuer?: string }).issuer === root;
    } catch {
        return false;
    }
};
