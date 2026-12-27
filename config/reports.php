<?php

/*
|--------------------------------------------------------------------------
| Reports, analytics and audit (Phase 14)
|--------------------------------------------------------------------------
|
| Every figure is computed from the school's (or the platform's) own records when a report is opened: nothing is
| cached or estimated. These values only bound how much is shown or downloaded at once, and set the thresholds of the
| reports that pick out students; they never change a calculation.
|
*/

return [

    // Rows per page of the reports that list individual records (students, staff, audit entries).
    'per_page' => (int) env('REPORTS_PER_PAGE', 50),

    // Largest download (rows). A bigger report is refused with a request to narrow the filters, so a download stays a
    // report and never becomes a bulk copy of the school's records. Downloads are built and sent at once, never stored.
    'export_max_rows' => (int) env('REPORTS_EXPORT_MAX_ROWS', 5000),

    // "Students with frequent absences": attendance rate (present + late over all marks) below this percentage, with at
    // least the minimum number of marks so a single register does not single a student out.
    'frequent_absence' => [
        'rate_below' => (float) env('REPORTS_ABSENCE_RATE_BELOW', 80),
        'minimum_marks' => (int) env('REPORTS_ABSENCE_MINIMUM_MARKS', 5),
    ],

    // "Students who may need academic support": failed at least this many subjects of a published examination (pass or
    // fail as decided by the examination's own grading system).
    'support_failed_subjects' => (int) env('REPORTS_SUPPORT_FAILED_SUBJECTS', 2),

    // Number of students in "Top performers". Only shown for complete, published results (see AcademicPerformanceReports).
    'top_students' => (int) env('REPORTS_TOP_STUDENTS', 10),

];
