import { Head, useForm } from '@inertiajs/react';
import { Lock } from 'lucide-react';

import { Field, SelectField, TextField } from '@/components/forms/fields';
import { PasswordInput } from '@/components/forms/password-input';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';

function ProfileForm({ base, profile }) {
    const form = useForm({ name: profile.name });

    return (
        <form
            className="panel space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(`${base}/account/profile`, { preserveScroll: true });
            }}
        >
            <h2 className="panel-title">Profile</h2>
            <TextField
                id="name"
                label="Name"
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
                maxLength={120}
            />
            <Field id="email" label="Email address" hint="You sign in with this address. Ask the school to change it.">
                <p id="email" className="field flex items-center text-muted-foreground">
                    {profile.email}
                </p>
            </Field>
            <Button type="submit" disabled={form.processing || form.data.name === profile.name}>
                Save name
            </Button>
        </form>
    );
}

function PasswordForm({ base }) {
    const form = useForm({ current_password: '', password: '', password_confirmation: '' });

    return (
        <form
            className="panel space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(`${base}/account/password`, { preserveScroll: true, onSuccess: () => form.reset() });
            }}
        >
            <h2 className="panel-title">Password</h2>
            {[
                ['current_password', 'Current password', 'current-password'],
                ['password', 'New password', 'new-password'],
                ['password_confirmation', 'Confirm the new password', 'new-password'],
            ].map(([key, label, autoComplete]) => (
                <Field key={key} id={key} label={label} error={form.errors[key]}>
                    <PasswordInput
                        id={key}
                        value={form.data[key]}
                        autoComplete={autoComplete}
                        onChange={(event) => form.setData(key, event.target.value)}
                    />
                </Field>
            ))}
            <Button type="submit" disabled={form.processing || !form.data.current_password || !form.data.password}>
                Change password
            </Button>
        </form>
    );
}

function ContactForm({ base, contact, contactMethods }) {
    const form = useForm({ ...contact });
    const set = (key) => (value) => form.setData(key, value);

    return (
        <form
            className="panel space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(`${base}/account/contact`, { preserveScroll: true });
            }}
        >
            <div>
                <h2 className="panel-title">Contact details</h2>
                <p className="mt-1 text-xs text-muted-foreground">
                    Kept on your guardian record at the school. Which children you are linked to is managed by the school.
                </p>
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <TextField id="phone" label="Phone" value={form.data.phone} onChange={set('phone')} error={form.errors.phone} />
                <TextField
                    id="alternative_phone"
                    label="Other phone"
                    optional
                    value={form.data.alternative_phone}
                    onChange={set('alternative_phone')}
                    error={form.errors.alternative_phone}
                />
                <TextField
                    id="address_line"
                    label="Address"
                    optional
                    value={form.data.address_line}
                    onChange={set('address_line')}
                    error={form.errors.address_line}
                />
                <TextField id="city" label="Town or city" optional value={form.data.city} onChange={set('city')} error={form.errors.city} />
                <SelectField
                    id="preferred_contact_method"
                    label="Preferred contact"
                    optional
                    placeholder="No preference"
                    value={form.data.preferred_contact_method}
                    onChange={set('preferred_contact_method')}
                    options={contactMethods}
                    error={form.errors.preferred_contact_method}
                />
            </div>
            <Button type="submit" disabled={form.processing || !form.isDirty}>
                Save contact details
            </Button>
        </form>
    );
}

function PreferencesForm({ base, preferences }) {
    const initial = Object.fromEntries(
        preferences
            .filter((row) => row.configurable)
            .map((row) => [
                row.category,
                Object.fromEntries(row.channels.filter((c) => c.available && !c.mandatory).map((c) => [c.channel, c.enabled])),
            ]),
    );
    const form = useForm({ preferences: initial });
    const toggle = (category, channel, value) =>
        form.setData('preferences', { ...form.data.preferences, [category]: { ...form.data.preferences[category], [channel]: value } });
    const channels = preferences[0]?.channels ?? [];

    return (
        <form
            className="panel !p-0"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(`${base}/account/preferences`, { preserveScroll: true });
            }}
        >
            <div className="border-b p-5">
                <h2 className="panel-title">Notification preferences</h2>
                <p className="mt-1 text-xs text-muted-foreground">
                    Choose how each kind of message reaches you. Some messages always reach you (marked with a lock). A channel the school
                    has switched off cannot be chosen. Text messages (SMS) can be chosen only when the school sends them and a text message
                    provider is set up.
                </p>
            </div>
            <div className="table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Messages</th>
                            {channels.map((c) => (
                                <th key={c.channel} className="text-center">
                                    {c.label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {preferences.map((row) => (
                            <tr key={row.category}>
                                <td>
                                    <p className="font-medium">{row.label}</p>
                                    <p className="text-xs text-muted-foreground">{row.description}</p>
                                </td>
                                {row.channels.map((c) => {
                                    const editable = row.configurable && c.available && !c.mandatory && c.schoolEnabled;
                                    const value = editable
                                        ? Boolean(form.data.preferences[row.category]?.[c.channel])
                                        : c.enabled && c.available;

                                    return (
                                        <td key={c.channel} className="text-center">
                                            <span className="inline-flex items-center gap-1.5">
                                                <Switch
                                                    aria-label={`${row.label}: ${c.label}`}
                                                    checked={value && (c.schoolEnabled || c.mandatory)}
                                                    disabled={!editable}
                                                    onCheckedChange={(checked) => toggle(row.category, c.channel, checked)}
                                                />
                                                {c.mandatory && <Lock className="size-3.5 text-muted-foreground" aria-label="Always on" />}
                                            </span>
                                        </td>
                                    );
                                })}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <div className="flex items-center gap-3 border-t p-4">
                <Button type="submit" disabled={form.processing || !form.isDirty}>
                    Save preferences
                </Button>
                <InputError message={form.errors.preferences} />
            </div>
        </form>
    );
}

/** The member's own account in this school (school area or portal). */
export function AccountPage({ base, profile, contact, contactMethods, preferences }) {
    return (
        <>
            <Head title="My account" />
            <PageHeader
                title="My account"
                description="Your name, password and how the school's messages reach you."
                breadcrumbs={[{ title: base === '/portal' ? 'Portal' : 'School', href: base }, { title: 'My account' }]}
            />
            <div className="grid gap-5 xl:grid-cols-2">
                <ProfileForm base={base} profile={profile} />
                <PasswordForm base={base} />
                {contact && <ContactForm base={base} contact={contact} contactMethods={contactMethods} />}
            </div>
            <div className="mt-5">
                <PreferencesForm base={base} preferences={preferences} />
            </div>
        </>
    );
}
