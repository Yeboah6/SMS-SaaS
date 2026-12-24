<?php

namespace App\Services\Examinations;

use App\Support\Pdf\SimplePdf;

/**
 * Renders a report card's content (the frozen snapshot of a published card, or a live draft preview) as a PDF with the
 * same small writer used for billing documents. Draft previews are marked as drafts on every heading.
 */
class ReportCardDocument
{
    /**
     * @param  array<string, mixed>  $card  ReportCardService::content()
     */
    public function render(array $card, bool $draft = false): string
    {
        $school = $card['school'];
        $pdf = new SimplePdf(($card['student']['name'] ?? 'Student').' - '.($card['examination'] ?? 'Report card'));

        if (! empty($school['primaryColor'])) {
            $pdf->bar($school['primaryColor'], 6);
        }

        $pdf->centered((string) $school['name'], 16, true);

        if (! empty($school['motto'])) {
            $pdf->centered((string) $school['motto'], 9);
        }

        $contact = collect([$school['address'] ?? null, $school['phone'] ?? null, $school['email'] ?? null])->filter()->implode('  ·  ');

        if ($contact !== '') {
            $pdf->centered($contact, 8);
        }

        $pdf->space(6)->centered(($draft ? 'DRAFT - ' : '').'REPORT CARD', 12, true)
            ->centered(trim(($card['examination'] ?? '').' · '.($card['term'] ?? '').' · '.($card['academicYear'] ?? ''), ' ·'), 9)
            ->space(4)->rule();

        $pdf->row('Student', (string) ($card['student']['name'] ?? ''), 10, true)
            ->row('Admission number', (string) ($card['student']['admissionNumber'] ?? '-'))
            ->row('Class', (string) ($card['class'] ?? '-'));

        if (($card['summary']['position'] ?? null) !== null) {
            $pdf->row('Position in class', $card['summary']['position'].' of '.$card['summary']['classSize']);
        }

        $pdf->space(4);

        $columns = [0, 150, 300, 345, 390, 430];
        $pdf->columns(['Subject', 'Components', 'Score', 'Grade', 'Pos.', 'Remark'], $columns, 9, true, '#EEF1F5');

        foreach ($card['subjects'] as $subject) {
            $parts = collect($subject['components'])->map(fn ($c) => $c['name'].' '.match ($c['status']) {
                'scored' => self::number($c['score']).'/'.self::number($c['max']),
                'absent' => 'absent',
                'exempt' => 'exempt',
                default => '-',
            })->implode(', ');

            $pdf->columns([
                (string) $subject['subject'],
                $parts,
                $subject['exempt'] ? 'Exempt' : ($subject['score'] === null ? 'Incomplete' : self::number($subject['score'])),
                (string) ($subject['grade'] ?? '-'),
                $subject['position'] === null ? '' : (string) $subject['position'],
                (string) ($subject['teacherRemark'] ?? $subject['gradeRemark'] ?? ''),
            ], $columns, 8.5);
        }

        $summary = $card['summary'];
        $pdf->space(4)->rule()
            ->row('Subjects graded', $summary['graded'].' of '.$summary['subjects'])
            ->row('Total', $summary['total'] === null ? '-' : self::number($summary['total']))
            ->row('Average', $summary['average'] === null ? '-' : self::number($summary['average']).'%', 10, true);

        if (($summary['gradePointAverage'] ?? null) !== null) {
            $pdf->row('Grade point average', self::number($summary['gradePointAverage']));
        }

        $pdf->row('Subjects passed', (string) $summary['passed']);

        $attendance = $card['attendance'] ?? null;

        if ($attendance && $attendance['total'] > 0) {
            $pdf->space(4)->text('Attendance this term', 10, true)
                ->row('Days present (including late)', $attendance['attended'].' of '.$attendance['total'].($attendance['rate'] !== null ? ' ('.$attendance['rate'].'%)' : ''))
                ->row('Absent / excused / sick', $attendance['counts']['absent'].' / '.$attendance['counts']['excused'].' / '.$attendance['counts']['sick']);
        }

        $pdf->space(4)->rule()->text("Class teacher's remark", 10, true)
            ->paragraph((string) ($card['remarks']['classTeacher'] ?? '-'), 9);

        if (! empty($card['remarks']['classTeacherBy'])) {
            $pdf->text('- '.$card['remarks']['classTeacherBy'], 8);
        }

        $pdf->space(4)->text("Head's remark", 10, true)->paragraph((string) ($card['remarks']['head'] ?? '-'), 9);

        if (! empty($card['remarks']['headBy'])) {
            $pdf->text('- '.$card['remarks']['headBy'], 8);
        }

        if (! empty($card['gradingKey'])) {
            $pdf->space(6)->rule()->text('Grading key ('.($card['gradingSystem'] ?? '').')', 9, true);
            $keyColumns = [0, 60, 150, 300];

            foreach ($card['gradingKey'] as $band) {
                $pdf->columns([
                    (string) $band['code'],
                    (string) $band['range'],
                    (string) ($band['description'] ?? ''),
                    trim(($band['remark'] ?? '').($band['grade_point'] !== null ? '  ('.self::number($band['grade_point']).' points)' : '')),
                ], $keyColumns, 8);
            }
        }

        if (! empty($card['publication']['incomplete'])) {
            $pdf->space(4)->text('Some results were published before every mark was entered.', 8);
        }

        return $pdf->output();
    }

    private static function number(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        $formatted = number_format((float) $value, 2, '.', '');

        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }
}
