<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. The school messages whose wording a school may change. Each template is plain text with {{ variable }}
 * placeholders from a fixed list; nothing in a template is ever executed (see CommunicationTemplates).
 *
 * - Messages are sent by the application when something happens (subject and body, in the app and by email).
 * - Invitations add the template's lines to the standard invitation email; the link and expiry are always added.
 * - Announcement starters pre-fill the announcement form; the staff member edits the text before publishing.
 */
enum TemplateKey: string
{
    use HasLabels;

    case StudentAdmission = 'student_admission';
    case ParentInvitation = 'parent_invitation';
    case StudentInvitation = 'student_invitation';
    case StaffInvitation = 'staff_invitation';
    case AttendanceAlert = 'attendance_alert';
    case FeeReminder = 'fee_reminder';
    case PaymentConfirmation = 'payment_confirmation';
    case ExaminationAnnouncement = 'examination_announcement';
    case ResultPublication = 'result_publication';
    case GeneralAnnouncement = 'general_announcement';

    public function label(): string
    {
        return match ($this) {
            self::StudentAdmission => 'Student admission',
            self::ParentInvitation => 'Parent portal invitation',
            self::StudentInvitation => 'Student portal invitation',
            self::StaffInvitation => 'Staff invitation',
            self::AttendanceAlert => 'Attendance alert',
            self::FeeReminder => 'Fee reminder',
            self::PaymentConfirmation => 'Payment confirmation',
            self::ExaminationAnnouncement => 'Examination announcement',
            self::ResultPublication => 'Result publication',
            self::GeneralAnnouncement => 'General announcement',
        };
    }

    /** message, invitation or starter */
    public function kind(): string
    {
        return match ($this) {
            self::ParentInvitation, self::StudentInvitation, self::StaffInvitation => 'invitation',
            self::ExaminationAnnouncement, self::GeneralAnnouncement => 'starter',
            default => 'message',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::StudentAdmission => 'Sent to the portal accounts of a student\'s guardians when the student is admitted to a class.',
            self::ParentInvitation => 'Added to the invitation email when a guardian is invited to the parent portal.',
            self::StudentInvitation => 'Added to the invitation email when a student is invited to the student portal.',
            self::StaffInvitation => 'Added to the invitation email when a member of staff is invited.',
            self::AttendanceAlert => 'Sent to guardians who receive academic messages when their child is marked absent (if attendance alerts are on).',
            self::FeeReminder => 'Sent to guardians who receive financial messages when finance staff send a fee reminder.',
            self::PaymentConfirmation => 'Sent to guardians who receive financial messages when a fee payment is recorded.',
            self::ExaminationAnnouncement => 'Starting text for an examination announcement.',
            self::ResultPublication => 'Sent to guardians and students when examination results are published.',
            self::GeneralAnnouncement => 'Starting text for a general announcement.',
        };
    }

    /**
     * The placeholders this template may use, with what each one holds.
     *
     * @return array<string, string>
     */
    public function variables(): array
    {
        $common = ['school_name' => 'The school\'s name'];
        $recipient = ['recipient_name' => 'The name of the person receiving the message'];

        return match ($this) {
            self::StudentAdmission => $common + $recipient + ['student_name' => 'The student\'s name', 'class_name' => 'The class (and stream) admitted to'],
            self::ParentInvitation => $common + ['guardian_name' => 'The guardian\'s name', 'student_names' => 'The children linked to the guardian'],
            self::StudentInvitation => $common + ['student_name' => 'The student\'s name'],
            self::StaffInvitation => $common + ['role_name' => 'The role offered'],
            self::AttendanceAlert => $common + $recipient + ['student_name' => 'The student\'s name', 'date' => 'The date of the register', 'status' => 'The mark (for example Absent)', 'class_name' => 'The class (and stream)'],
            self::FeeReminder => $common + $recipient + ['student_name' => 'The student\'s name', 'balance' => 'The amount still owed', 'invoice_count' => 'How many invoices are unpaid', 'due_date' => 'The earliest due date'],
            self::PaymentConfirmation => $common + $recipient + ['student_name' => 'The student\'s name', 'amount' => 'The amount paid', 'receipt_number' => 'The receipt number', 'payment_date' => 'The date of the payment'],
            self::ExaminationAnnouncement => $common + ['term_name' => 'The current term'],
            self::ResultPublication => $common + $recipient + ['student_name' => 'The student\'s name', 'examination' => 'The examination'],
            self::GeneralAnnouncement => $common + ['term_name' => 'The current term'],
        };
    }

    public function defaultSubject(): string
    {
        return match ($this) {
            self::StudentAdmission => '{{ student_name }} has been admitted to {{ school_name }}',
            self::ParentInvitation => 'Your parent portal account at {{ school_name }}',
            self::StudentInvitation => 'Your student portal account at {{ school_name }}',
            self::StaffInvitation => 'You have been invited to {{ school_name }}',
            self::AttendanceAlert => '{{ student_name }} was marked {{ status }} on {{ date }}',
            self::FeeReminder => 'School fees reminder for {{ student_name }}',
            self::PaymentConfirmation => 'Payment received for {{ student_name }}',
            self::ExaminationAnnouncement => 'Examinations for {{ term_name }}',
            self::ResultPublication => 'Results published: {{ examination }}',
            self::GeneralAnnouncement => 'A message from {{ school_name }}',
        };
    }

    public function defaultBody(): string
    {
        return match ($this) {
            self::StudentAdmission => "Dear {{ recipient_name }},\n{{ student_name }} has been admitted to {{ class_name }} at {{ school_name }}. You can follow attendance, results and fees in the parent portal.",
            self::ParentInvitation => '{{ school_name }} has given {{ guardian_name }} access to the parent portal for {{ student_names }}. Accept the invitation to see attendance, published results and fees.',
            self::StudentInvitation => '{{ school_name }} has given {{ student_name }} access to the student portal, to see attendance, published results and the timetable.',
            self::StaffInvitation => '{{ school_name }} uses this system for its school records. Accept the invitation to set up your account as {{ role_name }}.',
            self::AttendanceAlert => "Dear {{ recipient_name }},\n{{ student_name }} ({{ class_name }}) was marked {{ status }} on {{ date }}. Please contact the school if you have any questions.",
            self::FeeReminder => "Dear {{ recipient_name }},\n{{ student_name }} has {{ invoice_count }} unpaid fee invoice(s) with {{ balance }} outstanding, first due on {{ due_date }}. Thank you for paying at your earliest convenience.",
            self::PaymentConfirmation => "Dear {{ recipient_name }},\nWe have received {{ amount }} for {{ student_name }} on {{ payment_date }} (receipt {{ receipt_number }}). Thank you.",
            self::ExaminationAnnouncement => 'The examinations for {{ term_name }} will take place as shown in the school calendar. Please make sure every student is prepared and attends on time.',
            self::ResultPublication => "Dear {{ recipient_name }},\nThe results of {{ examination }} for {{ student_name }} have been published. You can see them in the portal.",
            self::GeneralAnnouncement => 'Dear parents, students and staff,',
        };
    }
}
