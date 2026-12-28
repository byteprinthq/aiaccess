import './styles.css';
import { definePterodactylExtension, http } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

/** On the page of a server the entry is only there while AI access is switched on. One question for the whole visit. */
function useOn() {
    const { data } = useQuery({
        queryKey: ['aiaccess', 'here'],
        queryFn: async () => (await http.get<{ on: boolean }>('/api/client/extensions/aiaccess/here')).data.on,
        staleTime: 300_000,
        retry: false,
    });
    return data === true;
}

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('account', () => import('./Account'));
        screens.register('main', () => import('./Server'), { visible: useOn });
        screens.register('owner', () => import('./Owner'));
    },
});
