import { http, httpErrorToHuman, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

export type Right = 'view' | 'code' | 'settings' | 'secrets' | 'packages' | 'start' | 'console';

export interface Job {
    id: string;
    kind: 'deploy' | 'auto' | 'package' | 'install' | 'audit' | 'starter';
    state: 'running' | 'done' | 'failed';
    label: string;
    at: string;
    steps: { key: string; state: 'waiting' | 'running' | 'done' | 'failed' | 'skipped' }[];
    output: string[];
    problem: { key: string; values: Record<string, string> } | null;
    result: {
        same?: boolean;
        missing?: string[];
        file?: string;
        set?: boolean;
        site?: boolean;
        added?: number;
        changed?: number;
        removed?: number;
        kept?: string[];
        copy?: string | null;
        message?: string;
        audit?: { total: number; found: { name: string; level: string; title: string }[] } | null;
    } | null;
}

export interface Overview {
    can: Record<Right, boolean>;
    state: string | null;
    uptime: number;
    crashing: boolean;
    crashes: number;
    health: { why: string; what: string; line: string } | null;
    image: string | null;
    project: {
        language: string | null;
        manager: string | null;
        files: string[];
        packages: { name: string; wanted: string; has: string | null; dev: boolean }[];
        presets: Record<string, string[]>;
        empty: boolean;
    } | null;
    missing: string[] | number;
    start: { name: string; value: string } | null;
    starters: { name: string; needs: string | null; asks: string[]; kind: 'bot' | 'site' }[];
    code: {
        address: string | null;
        branch: string;
        folder: string;
        commit: string;
        username: string;
        has_token: boolean;
        auto: 'off' | 'hook' | 'time';
        every: number;
        paused: boolean;
        history: { commit: string; message: string; author: string; time: number }[];
    };
    plan: { private: boolean; packages: boolean; starters: boolean; autodeploys: number; every: number };
    job: Job | null;
}

export interface Plan {
    commit: string;
    message: string;
    author: string;
    added: string[];
    changed: string[];
    removed: string[];
    kept: { path: string; why: 'edited' | 'here' | 'large' }[];
    left: string[];
    counts: { added: number; changed: number; removed: number };
}

export interface EnvRow {
    name: string;
    secret: boolean;
    there: boolean;
    set: boolean;
    value: string | null;
    expected: boolean;
    example: string;
}

export function useApi() {
    const { uuid } = useCurrentServerRequired().attributes;
    const base = `/api/client/servers/${uuid}/extensions/apps`;
    const client = useQueryClient();
    return {
        uuid,
        base,
        key: ['ext', 'apps', uuid],
        refresh: () => client.invalidateQueries({ queryKey: ['ext', 'apps', uuid] }),
    };
}

/** One request that changes something: its failure is said, and the page reads anew afterwards. */
export function useSend<T = unknown, V = void>(send: (value: V, base: string) => Promise<{ data: T }>, done?: (data: T, value: V) => void) {
    const { base, refresh } = useApi();
    return useMutation({
        mutationFn: async (value: V) => (await send(value, base)).data,
        onSuccess: (data, value) => done?.(data, value),
        onError: (error) => toast.error(httpErrorToHuman(error)),
        onSettled: () => void refresh(),
    });
}

export function useOverview() {
    const { base, key } = useApi();
    return useQuery({
        queryKey: key,
        queryFn: async () => (await http.get<Overview>(base)).data,
        // While something is in flight the page follows it; otherwise it asks seldom.
        refetchInterval: (query) => (query.state.data?.job?.state === 'running' ? 2500 : 30_000),
    });
}
