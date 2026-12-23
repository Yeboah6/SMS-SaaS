# Parents and guardians

## Records

`guardians` holds a contact: names, gender, phone (required), alternative phone, email, address, occupation,
preferred contact method and notes. Phone numbers are stored with spaces and punctuation removed, and emails in
lower case, so duplicates can be found.

A guardian is a **contact record, not an account**. No user account is created for a parent, and none is ever
attached because an email address or phone number matches. `guardians.user_id` is reserved for the later parent
portal, where a link will need a verified invitation.

## Links

`guardian_student` links a guardian to any number of students, and a student to any number of guardians, with:

| Column | Meaning |
|---|---|
| `relationship` | father, mother, guardian, grandparent, sibling, other, or a school-defined type |
| `is_primary` | The student's primary contact; at most one per student (database enforced) |
| `is_emergency_contact` | Call in an emergency |
| `can_pickup` | Allowed to collect the student |
| `receives_academic` | Receives academic communication (default yes) |
| `receives_financial` | Receives financial communication |
| `notes` | Free text |

The student's first guardian becomes the primary contact. Marking another link primary clears the previous primary
in the same transaction. Links are managed from the student page (`parents.manage_relationships`). An existing
guardian can be found with the lookup (`/school/parents/lookup`, this school only), or a new one created and linked in
one step. Audited as `parents.linked`, `parents.link_updated` and `parents.unlinked`, with flag names only.

## Relationship types

The built-in types are fixed. A school can add up to 20 of its own in Settings → People (lower case, 2 to 40
characters, for example `uncle` or `foster parent`). A link must use one of the school's types.

## Duplicates

Creating or editing a guardian whose phone (either number) or email is already on another guardian of the same
school is refused with a message naming that person. The user can link the existing record instead, or confirm that
this is a different person (`confirm_duplicate`). Guardians of other schools are never considered or shown.

## Deleting

A guardian linked to any student cannot be deleted. Remove the links first. Deletion is soft.
