import { Head } from '@inertiajs/react';

import { StudentForm } from '@/components/people/student-form';

import { PageHeader } from '@/components/shared/page-header';

export default function EditStudent({ student, options, numbering }) {
    return (
        <>
            <Head title={`Edit ${student.name}`} />
            <PageHeader
                title={`Edit ${student.name}`}
                breadcrumbs={[
                    { title: 'Students', href: '/school/students' },
                    { title: student.name, href: `/school/students/${student.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <StudentForm student={student} options={options} manualNumbers={numbering.manual} />
            </div>
        </>
    );
}
