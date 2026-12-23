import { Head } from '@inertiajs/react';

import { StudentForm } from '@/components/people/student-form';

import { PageHeader } from '@/components/shared/page-header';
import { useAuthorization } from '@/hooks/use-authorization';

export default function CreateStudent({ options, admit, numbering }) {
    const { can } = useAuthorization();

    return (
        <>
            <Head title="Add student" />
            <PageHeader
                title="Add student"
                description="Record a new student. Admit them now to place them in a class, or save them as an applicant and admit them later from Admissions."
                breadcrumbs={[{ title: 'Students', href: '/school/students' }, { title: 'Add' }]}
            />
            <div className="panel max-w-5xl">
                <StudentForm
                    options={options}
                    manualNumbers={numbering.manual}
                    numberExample={numbering.example}
                    canAdmit={can('students.admit')}
                    admit={admit}
                />
            </div>
        </>
    );
}
