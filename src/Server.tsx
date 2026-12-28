import { PageHeading, ServerContentBlock, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { getServer } from './api';
import { StepList, WaitingSteps } from './parts';
import { useWords } from './words';

/** What AI programs did on this server. Connections are made in the account, not here. */
export default function Server() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, dir, ready } = useWords();
    const client = useQueryClient();
    const { data } = useQuery({ queryKey: ['aiaccess', 'server', uuid], queryFn: () => getServer(uuid), retry: false, refetchInterval: 4000 });
    return (
        <ServerContentBlock title={ready ? t('title') : ''}>
            <div className='aiax-page' dir={dir}>
                {!ready ? <Spinner centered /> : (
                    <>
                        <PageHeading title={t('title')} description={t('server_about')} />
                        {data?.level === '' && <section className='aiax-box'><p>{t('closed_plan')}</p></section>}
                        <WaitingSteps all={data?.waiting ?? []} changed={() => void client.invalidateQueries({ queryKey: ['aiaccess'] })} />
                        <StepList name={['server', uuid]} load={(before) => getServer(uuid, before)}>
                            <p><a className='aiax-link' href='/account/aiaccess'>{t('to_account')}</a></p>
                        </StepList>
                    </>
                )}
            </div>
        </ServerContentBlock>
    );
}
