<?php

namespace App\Enums;

enum SchoolFileCategory: string
{
    case Logos = 'logos';
    case Students = 'students';
    case Staff = 'staff';
    case ReportCards = 'report-cards';
    case Invoices = 'invoices';
    case Documents = 'documents';
    case Exports = 'exports';
}
