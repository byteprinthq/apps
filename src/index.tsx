import './styles.css';
import { definePterodactylExtension, http } from '@pterodactyl/sdk';
import { useSuspenseQuery } from '@tanstack/react-query';
import { useOpen, useSaid } from './plans';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', named(() => import('./Page')), {
            // Only for servers that run a program of the person's own.
            visible: function useAppServer({ server }) {
                const open = useOpen('apps', server);
                const uuid = server?.attributes.uuid ?? '';
                const said = useSaid<{ show: boolean }>('apps', uuid);
                const asks = !!uuid && open && !said;
                // Only the panel knows which eggs run apps. Mostly it has said so with the server; if not it is asked, and until it has answered the panel
                // waits: a page opened by its address would say 404.
                const { data } = useSuspenseQuery({
                    queryKey: ['ext', 'apps', 'here', uuid, asks],
                    queryFn: async (): Promise<{ show: boolean; unknown?: boolean }> => {
                        try {
                            return (await http.get<{ show: boolean }>(`/api/client/servers/${uuid}/extensions/apps/here`)).data;
                        } catch {
                            // Unknown is not "no": it is asked again soon.
                            return { show: false, unknown: true };
                        }
                    },
                    initialData: asks ? undefined : { show: false },
                    staleTime: ({ state }) => (!asks ? Infinity : state.data?.unknown ? 5000 : 60_000),
                    retry: false,
                });
                return open && (said ?? data).show;
            },
        });
    },
});
