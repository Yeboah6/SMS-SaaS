import { ErrorPage } from '@/components/shared/error-page';

const messages = {
    suspended: {
        status: 403,
        title: 'This school is temporarily unavailable',
        description: 'Access has been paused. Please contact the school administration or KEKStudios support.',
    },
    deactivated: {
        status: 410,
        title: 'This school is no longer available',
        description: 'This school account has been closed. Please contact KEKStudios support if you need help.',
    },
};

export default function SchoolUnavailable({ reason, schoolName }) {
    const message = messages[reason] ?? messages.suspended;

    return (
        <ErrorPage status={message.status} title={message.title} description={message.description} brandName={schoolName} action={false} />
    );
}
