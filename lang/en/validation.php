<?php

/*
 * Readable field names for Laravel's built-in validation messages, so a message names the field the person filled in:
 * "The class field is required." rather than "The school class id field is required.", and "The term 2 name field is
 * required." rather than "The terms.1.name field is required."
 *
 * Laravel merges this file with its own English messages: only names live here. A field that is not listed gets a name
 * made from its key (see App\Support\FieldNames). A name listed for a single key such as `school_class_id` is also used
 * where that key appears inside a list (`decisions.*.school_class_id`, unless the list entry below names it).
 *
 * `:position` is the row number (1, 2, 3 ...) in a list the person fills in row by row. Lists keyed by a student or
 * staff member (attendance registers, marks entry) are not numbered: their rows are labelled by name on the page.
 */
return [
    'attributes' => [
        // Single fields whose key does not read well.
        'q' => 'search',
        'dir' => 'sort direction',
        'school_class_id' => 'class',
        'class_id' => 'class',
        'class_stream_id' => 'stream',
        'stream_id' => 'stream',
        'academic_term_id' => 'term',
        'school_payment_method_id' => 'payment method',
        'timetable_period_id' => 'period',
        'timetable_room_id' => 'room',
        'sender_id' => 'sender ID',
        'storage_quota_mb' => 'storage allowance (MB)',
        'arrived_at' => 'arrival time',
        'departed_at' => 'departure time',
        'starts_at' => 'start time',
        'ends_at' => 'end time',
        'publish_at' => 'publishing time',
        'min_score' => 'minimum score',
        'max_score' => 'maximum score',

        // Academic year: terms.
        'terms.*.id' => 'term :position',
        'terms.*.name' => 'term :position name',
        'terms.*.code' => 'term :position code',
        'terms.*.sequence' => 'term :position order',
        'terms.*.start_date' => 'term :position start date',
        'terms.*.end_date' => 'term :position end date',

        // Grading system: grades.
        'bands.*.code' => 'grade :position code',
        'bands.*.min_score' => 'grade :position minimum score',
        'bands.*.max_score' => 'grade :position maximum score',
        'bands.*.grade_point' => 'grade :position grade point',
        'bands.*.is_pass' => 'grade :position pass',
        'bands.*.remark' => 'grade :position remark',
        'bands.*.description' => 'grade :position description',

        // Examination: assessment components.
        'components.*.name' => 'component :position name',
        'components.*.max_score' => 'component :position maximum score',
        'components.*.weight' => 'component :position weight',

        // Fee invoice: lines.
        'lines.*.description' => 'line :position description',
        'lines.*.fee_category_id' => 'line :position fee category',
        'lines.*.quantity' => 'line :position quantity',
        'lines.*.unit_amount' => 'line :position unit amount',

        // Inventory purchase or sale: rows.
        'items.*.inventory_item_id' => 'row :position item',
        'items.*.quantity' => 'row :position quantity',
        'items.*.unit_cost' => 'row :position unit cost',

        // Fee payment: the invoices it pays.
        'allocations.*.invoice_id' => 'row :position invoice',
        'allocations.*.amount' => 'row :position amount',

        // Announcement: the classes it is sent to.
        'targets.*.class_id' => 'row :position class',
        'targets.*.stream_id' => 'row :position stream',

        // Promotion preview: one row per student.
        'decisions.*.decision' => 'row :position decision',
        'decisions.*.school_class_id' => 'row :position class',
        'decisions.*.class_stream_id' => 'row :position stream',
        'decisions.*.reason' => 'row :position reason',
        'decisions.*.enrolment' => 'row :position enrolment',
    ],
];
