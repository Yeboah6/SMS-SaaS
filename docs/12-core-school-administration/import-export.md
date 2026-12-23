# Student import and export

## Import

Students → Import (`students.import`). Two steps: upload and preview, then confirm.

### Template

CSV or Excel (`.xlsx`), from `/school/students/imports/template?format=csv|xlsx`. Columns (* = required):

`admission_number`, `first_name`*, `middle_name`, `last_name`*, `gender`*, `date_of_birth`, `nationality`, `phone`,
`email`, `address_line`, `city`, `region`, `previous_school`, `class_code`, `stream`, `guardian_first_name`,
`guardian_last_name`, `guardian_phone`, `guardian_email`, `guardian_relationship`.

Headers are matched without regard to case, spaces or a trailing `*`, so `First Name*` is `first_name`.

### Upload and preview

The file (CSV or XLSX, at most `STUDENT_IMPORT_MAX_KB` and `STUDENT_IMPORT_MAX_ROWS` rows) is stored privately in the
school's folder and checked. **Nothing is created at this step.**

- **Academic year (when enrolling):** the year must not be closed, and the enrolment date (today unless another is
  chosen) must not be after the year's end. Otherwise the upload is refused before any row is read.
- **Header:** missing required columns, unknown columns and repeated columns fail the whole file with a message, as
  does a file with no rows. A failed file is deleted at once.
- **Rows:** each row is validated: required names and gender (`F`/`M`/`girl`/`boy` are accepted); dates as
  `YYYY-MM-DD`, `DD/MM/YYYY` or an Excel date; phone and email formats; relationship one of the school's types; guardian
  first name, last name and phone together. When enrolling, `class_code` must be an active class, and `stream` one of
  its active streams if it has any. Admission numbers are refused unless the school allows manual numbers, because
  the school generates them.
- **Duplicates:** the same admission number, or the same name and date of birth, as an earlier row of the file or an
  existing student. These rows are marked *duplicate* and not imported.
- **Permissions:** enrolling needs `students.admit`; guardian columns need `parents.create` and
  `parents.manage_relationships`.

Row numbers in messages are the rows of the file or sheet (the header is row 1), even when blank lines are skipped
or, in Excel, left out of the saved file. The
preview shows every row with its status and errors, and, when enrolling, whether the valid rows fit the school's
capacity.

Imported rows are stored encrypted (`data_import_rows.payload`).

### Confirm

Under the school lock:

1. With enrolment, **capacity is checked for all valid rows together**. If they do not all fit, nothing is imported
   ([capacity.md](capacity.md)).
2. Each valid row is created in its own savepoint: the student, the enrolment if requested, and the guardian. An
   existing guardian with the same phone number is reused, otherwise a new one is created. The guardian is linked as
   the primary and emergency contact.
3. A row that fails at this point (for example, its class was made inactive since the preview) is marked invalid with
   its errors; the others are imported.
4. The import is marked completed, audited (`students.import_completed`), and the uploaded file is deleted.

An import can be confirmed only once. A preview can be cancelled instead, which deletes the file.

### Rows to correct

`/school/students/imports/{id}/failed` downloads the invalid and duplicate rows as CSV, with the original columns
plus `row` and `errors`, ready to correct and upload again. Every import is listed in the import history.

## Export

Students → Export (`students.export`) writes the **current search and filters** to CSV or XLSX, generated on the
server.

| Column group | Exported to |
|---|---|
| Admission number, names, gender, status, class, stream, admission date | Everyone with `students.export` |
| Date of birth, phone, email, city, region, primary guardian and phone | Only holders of `students.view_sensitive` |
| Medical information, support needs, notes, documents | **Never** |

Cells starting with `=`, `+`, `-`, `@`, tab or carriage return are prefixed with `'`, so a spreadsheet does not run
them as formulas (CSV injection). CSV files have a UTF-8 byte order mark so Excel reads accents correctly. Each
export is audited (`students.exported`), with format, row count, filters and whether personal details were
included.

Spreadsheets are read and written by the project's own small reader and writer (`App\Support\Spreadsheet`), so no
dependency was added. XLSX is read with external entities and network access disabled, and a document type
declaration is refused.
