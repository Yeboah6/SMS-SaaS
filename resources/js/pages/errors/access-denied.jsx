import { ErrorPage } from '@/components/shared/error-page';

export default function AccessDenied() {
    return (
        <ErrorPage
            status={403}
            title="Access denied"
            description="You do not have permission to open this page. Contact your administrator if you think this is a mistake."
        />
    );
}
