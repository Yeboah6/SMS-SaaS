<?php

namespace App\Enums\Storage;

use App\Enums\Concerns\HasLabels;

/** Phase 13. What a stored school file is, for the storage usage by category. */
enum StorageCategory: string
{
    use HasLabels;

    case StudentDocuments = 'student_documents';
    case StaffDocuments = 'staff_documents';
    case Photos = 'photos';
    case Branding = 'branding';
    case Finance = 'finance';
    case Inventory = 'inventory';
    case Notes = 'notes';
    case Imports = 'imports';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::StudentDocuments => 'Student documents',
            self::StaffDocuments => 'Staff documents',
            self::Photos => 'Profile photos',
            self::Branding => 'Logo and branding',
            self::Finance => 'Finance attachments',
            self::Inventory => 'Inventory images',
            self::Notes => 'Note attachments',
            self::Imports => 'Import files',
            self::Other => 'Other files',
        };
    }
}
