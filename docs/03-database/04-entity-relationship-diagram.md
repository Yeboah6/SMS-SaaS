# 04 — Entity relationship diagrams

Diagrams are Mermaid and render in GitHub, GitLab and most Markdown viewers.

- **Section 1** shows tables that **exist in MySQL** (Phases 1 to 4).
- **Section 2** shows **planned** relationships by module. Those tables are *designed only*; they have no migration yet.
- On every school-owned table the `school_id` → `schools` relationship exists but is omitted from the planned diagrams to keep them readable.

Cardinality: `||--o{` one-to-many, `||--o|` one-to-one, `|o--o{` optional one-to-many.

## 1. Implemented schema

```mermaid
erDiagram

    schools {
        BIGINT id PK
        CHAR_26 public_id UK
        VARCHAR_255 name
        VARCHAR_63 slug UK
        VARCHAR_20 code UK
        VARCHAR_20 type
        VARCHAR_20 status
        VARCHAR_255 email
        VARCHAR_32 phone
        VARCHAR_255 address_line
        VARCHAR_100 city
        VARCHAR_100 region
        VARCHAR_16 digital_address
        CHAR_2 country
        VARCHAR_64 timezone
        CHAR_3 currency
        TIMESTAMP activated_at
        TIMESTAMP suspended_at
        TIMESTAMP created_at
        TIMESTAMP updated_at
        TIMESTAMP deleted_at
    }
    school_domains {
        BIGINT id PK
        BIGINT school_id FK
        VARCHAR_253 domain UK
        VARCHAR_20 type
        TINYINT_1 is_primary
        TINYINT_1 is_active
        VARCHAR_20 verification_status
        VARCHAR_64 verification_token
        TIMESTAMP verified_at
        TIMESTAMP created_at
        TIMESTAMP updated_at
        BIGINT primary_school_id
    }
    school_profiles {
        BIGINT id PK
        BIGINT school_id FK
        VARCHAR_255 legal_name
        VARCHAR_255 motto
        TEXT description
        SMALLINT founded_year
        VARCHAR_64 registration_number
        VARCHAR_32 tax_identification_number
        VARCHAR_100 district
        VARCHAR_255 website
        VARCHAR_255 logo_path
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    school_settings {
        BIGINT id PK
        BIGINT school_id FK
        VARCHAR_50 category
        VARCHAR_100 setting_key
        TEXT setting_value
        VARCHAR_20 value_type
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    academic_years {
        BIGINT id PK
        BIGINT school_id FK
        VARCHAR_50 name
        DATE start_date
        DATE end_date
        VARCHAR_20 status
        TIMESTAMP closed_at
        TIMESTAMP created_at
        TIMESTAMP updated_at
        BIGINT active_school_id
    }
    academic_terms {
        BIGINT id PK
        BIGINT school_id FK
        BIGINT academic_year_id FK
        VARCHAR_50 name
        TINYINT term_number
        DATE start_date
        DATE end_date
        VARCHAR_20 status
        TIMESTAMP closed_at
        TIMESTAMP created_at
        TIMESTAMP updated_at
        BIGINT active_school_id
    }
    school_memberships {
        BIGINT id PK
        CHAR_26 public_id UK
        BIGINT school_id FK
        BIGINT user_id FK
        VARCHAR_20 status
        TIMESTAMP invited_at
        TIMESTAMP joined_at
        TIMESTAMP suspended_at
        TIMESTAMP revoked_at
        BIGINT invited_by FK
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    school_invitations {
        BIGINT id PK
        CHAR_26 public_id UK
        BIGINT school_id FK
        BIGINT invited_by FK
        VARCHAR_255 email
        CHAR_64 token_hash UK
        BIGINT intended_role_id FK
        VARCHAR_20 status
        TIMESTAMP expires_at
        TIMESTAMP accepted_at
        TIMESTAMP revoked_at
        BIGINT accepted_by FK
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    roles {
        BIGINT id PK
        BIGINT school_id
        VARCHAR_255 name
        VARCHAR_255 guard_name
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    permissions {
        BIGINT id PK
        VARCHAR_255 name
        VARCHAR_255 guard_name
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    model_has_roles {
        BIGINT role_id FK
        VARCHAR_255 model_type
        BIGINT model_id
        BIGINT school_id
    }
    model_has_permissions {
        BIGINT permission_id FK
        VARCHAR_255 model_type
        BIGINT model_id
        BIGINT school_id
    }
    role_has_permissions {
        BIGINT permission_id FK
        BIGINT role_id FK
    }
    school_audit_logs {
        BIGINT id PK
        BIGINT school_id FK
        BIGINT user_id FK
        VARCHAR_100 action
        VARCHAR_100 auditable_type
        BIGINT auditable_id
        JSON metadata
        VARCHAR_45 ip_address
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    platform_audit_logs {
        BIGINT id PK
        BIGINT user_id FK
        BIGINT school_id FK
        VARCHAR_100 action
        VARCHAR_100 auditable_type
        BIGINT auditable_id
        JSON metadata
        VARCHAR_45 ip_address
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    users {
        BIGINT id PK
        VARCHAR_255 name
        VARCHAR_255 email UK
        TIMESTAMP email_verified_at
        VARCHAR_255 password
        VARCHAR_30 status
        TIMESTAMP suspended_at
        TIMESTAMP last_login_at
        VARCHAR_100 remember_token
        TIMESTAMP created_at
        TIMESTAMP updated_at
    }
    schools ||--o{ school_domains : "school_id"
    schools ||--o| school_profiles : "school_id"
    schools ||--o{ school_settings : "school_id"
    schools ||--o{ academic_years : "school_id"
    schools ||--o{ academic_terms : "school_id"
    academic_years ||--o{ academic_terms : "academic_year_id"
    schools ||--o{ school_memberships : "school_id"
    users ||--o{ school_memberships : "user_id"
    users |o--o{ school_memberships : "invited_by"
    schools ||--o{ school_invitations : "school_id"
    users |o--o{ school_invitations : "invited_by"
    roles ||--o{ school_invitations : "intended_role_id"
    users |o--o{ school_invitations : "accepted_by"
    roles ||--o{ model_has_roles : "role_id"
    permissions ||--o{ model_has_permissions : "permission_id"
    permissions ||--o{ role_has_permissions : "permission_id"
    roles ||--o{ role_has_permissions : "role_id"
    schools ||--o{ school_audit_logs : "school_id"
    users |o--o{ school_audit_logs : "user_id"
    users |o--o{ platform_audit_logs : "user_id"
    schools |o--o{ platform_audit_logs : "school_id"
    users ||--o{ sessions : "user_id"
```


## 2. Planned relationships by module (not yet in MySQL)


### 5.1 Platform and school structure

```mermaid
erDiagram
    academic_terms |o--o{ school_calendar_events : "academic_term_id"
    users |o--o{ school_onboarding_records : "assigned_to"
```


### 5.2 Authentication and authorization

```mermaid
erDiagram
    users ||--o| user_profiles : "user_id"
    users |o--o{ login_histories : "user_id"
```


### 5.3 Student management

```mermaid
erDiagram
    users |o--o{ students : "user_id"
    students ||--o{ student_admissions : "student_id"
    academic_years ||--o{ student_admissions : "academic_year_id"
    class_levels |o--o{ student_admissions : "applying_class_level_id"
    users |o--o{ student_admissions : "decided_by"
    students ||--o{ student_enrollments : "student_id"
    academic_years ||--o{ student_enrollments : "academic_year_id"
    classes ||--o{ student_enrollments : "class_id"
    class_streams |o--o{ student_enrollments : "class_stream_id"
    students ||--o{ student_documents : "student_id"
    stored_files ||--o{ student_documents : "stored_file_id"
    users |o--o{ student_documents : "uploaded_by"
    students ||--o{ student_notes : "student_id"
    users |o--o{ student_notes : "author_id"
    students ||--o{ student_promotions : "student_id"
    student_enrollments ||--o{ student_promotions : "from_enrollment_id"
    student_enrollments |o--o{ student_promotions : "to_enrollment_id"
    users |o--o{ student_promotions : "decided_by"
    students ||--o{ student_transfers : "student_id"
    users |o--o{ student_transfers : "recorded_by"
    students ||--o{ student_status_histories : "student_id"
    users |o--o{ student_status_histories : "changed_by"
```


### 5.4 Parent management

```mermaid
erDiagram
    users |o--o{ parents : "user_id"
    parents ||--o{ parent_contacts : "parent_id"
    parents ||--o{ parent_student : "parent_id"
    students ||--o{ parent_student : "student_id"
    parents ||--o{ parent_notification_preferences : "parent_id"
```


### 5.5 Teacher and staff management

```mermaid
erDiagram
    users |o--o{ staff : "user_id"
    staff_departments |o--o{ staff : "staff_department_id"
    staff |o--o{ staff_departments : "head_staff_id"
    staff ||--o| teachers : "staff_id"
    teachers ||--o{ teacher_assignments : "teacher_id"
    academic_years ||--o{ teacher_assignments : "academic_year_id"
    classes |o--o{ teacher_assignments : "class_id"
    staff ||--o{ staff_employment_histories : "staff_id"
    staff ||--o{ staff_school_identities : "staff_id"
    staff ||--o{ staff_identity_histories : "staff_id"
    staff_school_identities ||--o{ staff_identity_histories : "staff_school_identity_id"
    users |o--o{ staff_identity_histories : "performed_by"
```


### 5.6 Classes and subjects

```mermaid
erDiagram
    academic_years ||--o{ classes : "academic_year_id"
    class_levels ||--o{ classes : "class_level_id"
    teachers |o--o{ classes : "class_teacher_id"
    classes ||--o{ class_streams : "class_id"
    classes ||--o{ class_subjects : "class_id"
    subjects ||--o{ class_subjects : "subject_id"
    class_subjects ||--o{ subject_teacher_assignments : "class_subject_id"
    teachers ||--o{ subject_teacher_assignments : "teacher_id"
    academic_terms |o--o{ subject_teacher_assignments : "academic_term_id"
```


### 5.7 Attendance

```mermaid
erDiagram
    academic_terms ||--o{ attendance_sessions : "academic_term_id"
    classes |o--o{ attendance_sessions : "class_id"
    users |o--o{ attendance_sessions : "taken_by"
    attendance_sessions ||--o{ student_attendance : "attendance_session_id"
    students ||--o{ student_attendance : "student_id"
    staff ||--o{ staff_attendance : "staff_id"
    users |o--o{ attendance_corrections : "corrected_by"
```


### 5.8 School financial management

```mermaid
erDiagram
    fee_categories ||--o{ fee_structures : "fee_category_id"
    academic_terms ||--o{ fee_structures : "academic_term_id"
    class_levels |o--o{ fee_structures : "class_level_id"
    students ||--o{ student_fee_assignments : "student_id"
    fee_structures ||--o{ student_fee_assignments : "fee_structure_id"
    students ||--o{ fee_invoices : "student_id"
    parents |o--o{ fee_invoices : "parent_id"
    academic_terms ||--o{ fee_invoices : "academic_term_id"
    fee_invoices ||--o{ fee_invoice_items : "fee_invoice_id"
    fee_categories ||--o{ fee_invoice_items : "fee_category_id"
    students ||--o{ fee_payments : "student_id"
    parents |o--o{ fee_payments : "payer_parent_id"
    users |o--o{ fee_payments : "received_by"
    fee_payments ||--o{ payment_allocations : "fee_payment_id"
    fee_invoices ||--o{ payment_allocations : "fee_invoice_id"
    fee_payments ||--o| payment_receipts : "fee_payment_id"
    users |o--o{ payment_receipts : "issued_by"
    students ||--o{ student_scholarships : "student_id"
    scholarships ||--o{ student_scholarships : "scholarship_id"
    academic_years ||--o{ student_scholarships : "academic_year_id"
    expense_categories ||--o{ expenses : "expense_category_id"
    academic_terms |o--o{ expenses : "academic_term_id"
    users |o--o{ expenses : "recorded_by"
```


### 5.9 Examinations and results

```mermaid
erDiagram
    academic_terms ||--o{ examinations : "academic_term_id"
    examination_types ||--o{ examinations : "examination_type_id"
    examination_types ||--o{ assessment_components : "examination_type_id"
    examinations ||--o{ student_assessments : "examination_id"
    students ||--o{ student_assessments : "student_id"
    subjects ||--o{ student_assessments : "subject_id"
    assessment_components ||--o{ student_assessments : "assessment_component_id"
    users |o--o{ student_assessments : "recorded_by"
    grading_scales ||--o{ grading_scale_items : "grading_scale_id"
    examinations ||--o{ examination_results : "examination_id"
    students ||--o{ examination_results : "student_id"
    subjects ||--o{ examination_results : "subject_id"
    examinations ||--o{ result_publications : "examination_id"
    classes |o--o{ result_publications : "class_id"
    users |o--o{ result_publications : "published_by"
    students ||--o{ report_cards : "student_id"
    academic_terms ||--o{ report_cards : "academic_term_id"
    stored_files |o--o{ report_cards : "stored_file_id"
```


### 5.10 Timetable

```mermaid
erDiagram
    academic_terms ||--o{ timetable_versions : "academic_term_id"
    timetable_versions ||--o{ timetable_entries : "timetable_version_id"
    timetable_periods ||--o{ timetable_entries : "timetable_period_id"
    timetable_rooms |o--o{ timetable_entries : "timetable_room_id"
    class_subjects ||--o{ timetable_entries : "class_subject_id"
    teachers ||--o{ timetable_entries : "teacher_id"
```


### 5.11 Book inventory (no library management)

```mermaid
erDiagram
    book_categories ||--o{ books : "book_category_id"
    books ||--o| book_stock : "book_id"
    books ||--o{ book_stock_movements : "book_id"
    users |o--o{ book_stock_movements : "recorded_by"
    book_purchases ||--o{ book_purchase_items : "book_purchase_id"
    books ||--o{ book_purchase_items : "book_id"
    students |o--o{ book_sales : "student_id"
    parents |o--o{ book_sales : "parent_id"
    users |o--o{ book_sales : "sold_by"
    book_sales ||--o{ book_sale_items : "book_sale_id"
    books ||--o{ book_sale_items : "book_id"
```


### 5.12 Communications

```mermaid
erDiagram
    users |o--o{ announcements : "created_by"
    notification_templates |o--o{ notification_logs : "notification_template_id"
    users |o--o{ communication_messages : "sender_id"
    communication_messages ||--o{ communication_recipients : "communication_message_id"
    sms_transactions |o--o{ sms_logs : "sms_transaction_id"
```


### 5.13 SaaS subscription management

```mermaid
erDiagram
    subscription_plans ||--o{ plan_prices : "subscription_plan_id"
    subscription_plans ||--o{ plan_features : "subscription_plan_id"
    features ||--o{ plan_features : "feature_id"
    subscription_plans ||--o{ plan_limits : "subscription_plan_id"
    subscription_plans ||--o{ subscriptions : "subscription_plan_id"
    plan_prices ||--o{ subscriptions : "plan_price_id"
    subscriptions ||--o{ subscription_periods : "subscription_id"
    invoices |o--o{ subscription_periods : "invoice_id"
    subscriptions ||--o{ subscription_items : "subscription_id"
    addon_products |o--o{ subscription_items : "addon_product_id"
    subscriptions ||--o{ subscription_usage : "subscription_id"
    subscriptions ||--o{ subscription_histories : "subscription_id"
    users |o--o{ subscription_histories : "changed_by"
    subscriptions ||--o{ subscription_events : "subscription_id"
    subscriptions |o--o{ trial_records : "subscription_id"
```


### 5.14 SaaS billing and payments

```mermaid
erDiagram
    subscriptions |o--o{ invoices : "subscription_id"
    invoices ||--o{ invoice_items : "invoice_id"
    invoices |o--o{ payments : "invoice_id"
    payments |o--o{ payment_gateway_transactions : "payment_id"
    payments ||--o{ refunds : "payment_id"
    coupons ||--o{ coupon_redemptions : "coupon_id"
    invoices |o--o{ coupon_redemptions : "invoice_id"
```


### 5.15 Add-ons and SMS

```mermaid
erDiagram
    invoices |o--o{ addon_purchases : "invoice_id"
    addon_purchases ||--o{ addon_purchase_items : "addon_purchase_id"
    addon_products ||--o{ addon_purchase_items : "addon_product_id"
    sms_wallets ||--o{ sms_transactions : "sms_wallet_id"
    sms_wallets ||--o{ sms_allowance_allocations : "sms_wallet_id"
    academic_terms ||--o{ sms_allowance_allocations : "academic_term_id"
    users |o--o{ stored_files : "uploaded_by"
```


### 5.16 Platform operations

```mermaid
erDiagram
    users |o--o{ support_tickets : "opened_by"
    users |o--o{ support_tickets : "assigned_to"
    support_tickets ||--o{ support_ticket_messages : "support_ticket_id"
    users |o--o{ support_ticket_messages : "author_id"
    users |o--o{ school_audit_logs : "user_id"
    users |o--o{ platform_audit_logs : "user_id"
```


## 3. Key cardinalities

| Statement | Realised by |
|---|---|
| One school has many domains, settings, academic years | `school_domains.school_id`, `school_settings.school_id`, `academic_years.school_id` (implemented) |
| One school has one profile | `school_profiles.school_id` unique (implemented) |
| One academic year has many terms | `academic_terms.academic_year_id` (implemented) |
| One student has many enrolment records over time | `student_enrollments` unique per (student, academic year) |
| A student can have many parents; a parent many students | `parent_student` pivot model with relationship data |
| One class has many students through enrolment | `student_enrollments.class_id` |
| A subject can be taught in many classes; a teacher can teach many subjects | `class_subjects`, `subject_teacher_assignments` |
| One school has many subscriptions over time | `subscriptions.school_id` (platform level) |
| One subscription has many billing periods | `subscription_periods.subscription_id` |
| One platform invoice has many items | `invoice_items.invoice_id` |
| A platform payment relates to a platform invoice | `payments.invoice_id` — never to `fee_invoices` |

