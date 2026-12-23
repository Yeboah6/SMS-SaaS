import { Toaster as Sonner } from 'sonner';

function Toaster(props) {
    return <Sonner closeButton richColors position="bottom-right" {...props} />;
}

export { Toaster };
