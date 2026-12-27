# School reports: data sources and definitions

Every figure is worked out from the school's own records when the report is opened. "Period" filters are inclusive
(`from 00:00:00` to `to 23:59:59`; date columns compare dates). A term filter uses the term's start and end dates; a
year filter, the year's. Reports a user may not open do not appear in their directory and return 403 by URL.

## Management (H)

| Report | Source and rules |
|---|---|
| School overview | One line per area the user may see (students, capacity, staff, attendance this term, latest published examination, fees this term, stock value, low and out of stock, SMS credits, storage), each linking to its detailed report. Lines the user has no permission for are left out, not shown as zero. |
| Year-on-year trends | Per academic year: enrolments and new students (student reports), attendance rate (attendance), billed and received (Phase 11 `annual-collection`). Columns follow the same permissions. |

## A. Students (`reports.students.view`)

| Report | Source and rules |
|---|---|
| Student population | `students` by status and gender. Withdrawn, transferred, graduated and suspended records are their own rows; active students are those with status active. |
| Students by class and stream | Active enrolments of a year (default: the active year) per class and stream, by gender, against each class's capacity. |
| Enrolment by term | Per term of a year: enrolled at the start, at the end, joined and left during the term (from enrolment start and end dates). |
| Admissions | Students admitted per month in the period, by admission source. |
| Enrolment history and re-enrolment | Per academic year: enrolments, new students, re-enrolled students and how enrolments ended. |
| Transfers, withdrawals and graduations | Students who left in the period with their last class (paged). |
| Capacity utilisation | Active students (`ActiveStudentCounter`, the same count the subscription uses) against the subscription's permitted capacity (`CapacityService`), and each class against its capacity. |
| Guardian statistics | Guardians by relationship, with and without portal accounts, students with and without a guardian. Counts only. |

Teachers' student reports follow `StudentReach` (only their classes and streams), as on the student pages.

## B. Academics (`reports.academics.view` and `results.view` or `results.publish`)

Only **published** results are used (`result_publications`); draft marks are never reported. Grades, pass marks and
bands come from the **examination's own grading system** (`grading_bands`), never from a fixed scale.

| Report | Source and rules |
|---|---|
| Examination summary | Each published examination of the period: students, mean, pass rate, publication date, report cards issued. |
| Subject performance | Per subject of one examination (default: the latest published): results, mean, highest, lowest, pass rate. |
| Class and stream performance | The same per class and stream. |
| Grade distribution | Results per grade of the examination's grading system; grades that no longer exist in the system are listed separately; ungraded (incomplete or exempt) results are counted apart. |
| Top students | Ranked by average only when the publication is complete; students with any incomplete result are not ranked (the number left out is stated). Equal averages share a position. If results were published with missing marks, **no ranking is shown**. |
| Students needing support | Students who failed at least `reports.support_failed_subjects` (2) subjects (paged). |
| Participation and absence | Per subject: results, absences, exemptions. |
| Publication status | Which examinations and report cards are published. |
| Term comparison | Mean and pass rate of each term with published results. |

Teachers (without `academics.all_classes`) only see results of the classes and streams they teach (`TeacherScope`),
the same rule as the Phase 10 results pages.

## C. Attendance (`reports.attendance.view` and `attendance.view`)

Registers can only be taken on school days inside a term and not on closure days (Phase 10 rule enforced when the
register is saved), so reports count registers that were actually taken; a day without a register is not counted as
absence. Rates come from `AttendanceSummary::summarise()`, the Phase 10 definition: (present + late) ÷ all marks; excused
and sick marks count in the total but not as attended.

| Report | Source and rules |
|---|---|
| By day, week or month | Registers and marks of the period grouped by day, week (default) or month, optionally of one class or stream. |
| By class | Each class and stream register: marks per status and rate. |
| By student | Every student of a class with marks and rate (paged). |
| Frequent absences | Students whose rate is below `reports.frequent_absence.rate_below` (80 %) with at least `minimum_marks` (5) marks, so two missed days early in a term do not flag a student. |
| Term comparison | Student rate per term and, with `staff_attendance.view`, staff rate per term (one grouped query). |
| Staff attendance | Each staff member's marks and rate (needs `staff_attendance.view`). |

## D. Finance (`finance.reports.view`; Phase 11 pages)

School finance is separate from the platform subscription: these reports read only `fee_*`, `expenses` and
`school_payment_methods`, never `payments`, `invoices` or `refunds` (the SaaS tables).

- **Collected** = fee payments in a counted status (`FeePaymentStatus::countedValues()`) less **completed** refunds.
  Refunds awaiting the payment provider are listed but **never deducted**.
- **Income and expenditure** counts a stock purchase once: through the expense it created (Phase 11.1 links one expense
  to each received purchase), never again as a purchase.

| New report | Rules |
|---|---|
| Fee categories | Per category (fee, charge and item lines) on invoices that are not cancelled: invoices, fees billed, discounts, scholarships, net billed. Whole-invoice reductions are on a separate row. **Phase 14.1:** payments are allocated to whole invoices, not to single fees, so collection is shown exactly, with no estimate. **Collected** is the net billed on invoices paid in full. **Outstanding** is the net billed on invoices with nothing paid. **On invoices paid in part** is the net billed on part-paid invoices, which is not split by category. The summary gives the exact totals collected and still owed on the same invoices, the number of part-paid invoices, and what was paid on them. Reversed payments and completed refunds are already taken off what an invoice has been paid. A refund awaiting the provider is not taken off until it is confirmed. Term, year and class filters follow the term and class an invoice was billed for. |
| Collection trend | Received per week or month, less completed refunds; refunds awaiting the provider shown apart. |
| Payment methods | Received, refunded (completed only), net and share per payment method. |
| Refunds | Every refund with its status; completed, awaiting the provider and cancelled totals. |

## E. Inventory (`inventory.reports.view`; Phase 11 pages)

Costs use the weighted average cost kept on each item (Phase 11). There is no library module.

| New report | Rules |
|---|---|
| Out of stock | Active items with nothing on hand (`quantity_on_hand` = 0), with the date they ran out: the last stock movement that left 0. An item that was never stocked has no date and is counted in the summary. Inactive items are left out. A receipt, a correction or a voided sale that brings stock back above 0 removes the item. The category filter must be one of the school's categories. |
| Category performance | Per category for the period (default 365 days). **Bought:** units and cost of received purchases dated in the period. **Sold:** units, sales value and cost of goods sold of completed sales dated in the period, where cost is the unit cost recorded on each sale line (the weighted average at the time of sale), so voided sales are left out. **Written off:** damaged and lost movements in the period, at their recorded cost. **Stock value:** today's value, on hand × weighted average. The weighted average after a receipt is (on hand × average + quantity × cost) ÷ (on hand + quantity), kept to four decimals. |

## F. Staff (`reports.staff.view`)

No contact details, salaries, identity numbers, emergency contacts, documents or notes are shown in any staff report.

| Report | Source and rules |
|---|---|
| Staff population | Staff by employment status, teaching and non-teaching, gender. |
| Departments and job titles | Employed staff by department or job title. |
| Subject allocation | Each subject offered in each class with its teachers (open teaching assignments; a class-wide assignment without a subject covers every subject), and those without one (paged). |
| Staff accounts | Whether each staff member has an active, suspended or removed school account, a pending or expired invitation, or none (paged). |
| Staff activity (also needs `audit.view`) | Sign-ins and recorded actions per person from the activity log (paged). Sign-ins exist from Phase 14 onwards. |
| Staff attendance | As in C. |

## G. Communication, SMS and storage (`reports.communication.view`)

| Report | Extra permission | Source and rules |
|---|---|---|
| Announcements | — | Published and archived announcements with audience size and read count. No message text. |
| Notification delivery | `communication.deliveries.view` | In-app, e-mail and SMS deliveries per status, failure rate. |
| Delivery log | `communication.deliveries.view` | Each delivery with status and a shortened error (120 characters). **No message body.** |
| SMS usage by term | `sms.view` | Per term: included allowance received, used and **expired**; purchased credits bought and used; returned. Included and purchased credits are always separate columns. |
| SMS wallet | `sms.view` | Ledger totals per entry type and what is left of included (expires at term end) and purchased (never expires) credits. |
| SMS ledger | `sms.view` | Every wallet entry, optionally of one type (paged). |
| SMS delivery status | `sms.view` | Messages **accepted by the provider**, delivery **confirmed**, failed, undelivered and pending, kept apart: acceptance is never shown as delivery. |
| Failed and undelivered SMS | `sms.view` | Failures with the phone number masked and credits returned; **no message text**. |
| SMS trend | `sms.view` | Messages and credits used per month. |
| Storage usage | `storage.view` | Files and size per category against the school's storage. Storage that is not configured is shown as **"Not configured"**, never as unlimited. |
