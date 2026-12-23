<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Internal staff identities
    |--------------------------------------------------------------------------
    |
    | Teachers get a unique internal identity such as john.mensah@brightfutureacademy.school. It is an identifier
    | inside the platform, NOT an email inbox: nothing is created on a mail server and it cannot receive email.
    | A school may set its own namespace in Settings > People; otherwise "<school slug>.<suffix>".
    | No production domain is hardcoded.
    |
    */

    'identity' => [
        'suffix' => env('STAFF_IDENTITY_SUFFIX', 'school'),
        'max_attempts' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Private documents and photos
    |--------------------------------------------------------------------------
    |
    | Stored on the private school disk (tenancy.storage.disk) under schools/<id>/students|staff/. Never public.
    |
    */

    'documents' => [
        'max_kb' => (int) env('PEOPLE_DOCUMENT_MAX_KB', 5120),
        'types' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx'],
    ],

    'photos' => [
        'max_kb' => (int) env('PEOPLE_PHOTO_MAX_KB', 2048),
    ],

    /*
    |--------------------------------------------------------------------------
    | Student import
    |--------------------------------------------------------------------------
    */

    'import' => [
        'max_rows' => (int) env('STUDENT_IMPORT_MAX_ROWS', 1000),
        'max_kb' => (int) env('STUDENT_IMPORT_MAX_KB', 5120),
    ],

    'per_page' => 25,
];
