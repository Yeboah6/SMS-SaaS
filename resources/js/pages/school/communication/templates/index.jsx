import { Head, Link } from '@inertiajs/react';

import { PageHeader } from '@/components/shared/page-header';
import { Badge } from '@/components/ui/badge';
import { formatDate } from '@/utils/format';

const KIND_LABELS = { message: 'Sent automatically', invitation: 'Invitation email', starter: 'Announcement starter' };

/** The wording of the school's messages. Each can be changed or put back to the standard text. */
export default function TemplatesIndex({ templates }) {
    return (
        <>
            <Head title="Message templates" />
            <PageHeader
                title="Message templates"
                description="The wording of messages the school sends. Placeholders such as {{ student_name }} are filled in for each person."
                breadcrumbs={[{ title: 'Communication' }, { title: 'Message templates' }]}
            />
            <section className="panel !p-0">
                <div className="table-wrap">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th>Template</th>
                                <th>Kind</th>
                                <th>Subject</th>
                                <th>Wording</th>
                            </tr>
                        </thead>
                        <tbody>
                            {templates.map((t) => (
                                <tr key={t.key}>
                                    <td>
                                        <Link
                                            href={`/school/communication/templates/${t.key}/edit`}
                                            className="font-medium hover:text-primary"
                                        >
                                            {t.label}
                                        </Link>
                                        <p className="max-w-md text-xs text-muted-foreground">{t.description}</p>
                                    </td>
                                    <td className="text-xs">{KIND_LABELS[t.kind]}</td>
                                    <td className="max-w-xs truncate text-xs">{t.subject}</td>
                                    <td className="text-xs">
                                        {t.customised ? (
                                            <>
                                                <Badge>Customised</Badge>
                                                <p className="mt-1 text-muted-foreground">
                                                    {t.updatedBy} · {formatDate(t.updatedAt)}
                                                </p>
                                            </>
                                        ) : (
                                            <Badge variant="muted">Standard</Badge>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>
        </>
    );
}
