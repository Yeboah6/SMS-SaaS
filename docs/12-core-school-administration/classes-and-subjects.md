# Classes, streams and subjects

## Classes

`school_classes`: name and code (each unique in the school), level (for ordering), education level, description,
optional capacity (room size), status (`active` / `inactive`) and an optional class teacher, who must be an active
teacher of the same school.

A class's capacity cannot be set below its current number of active students. When a class is full, admission into
it is refused. This is separate from, and in addition to, the subscription capacity.

## Streams

`class_streams` divide a class (for example Basic 1 A and Basic 1 B). The name is unique within the class, and a stream
can have its own capacity, status and class teacher. When a class has active streams, every admission into it must
name one of **that class's** streams. A stream of another class, or of another school, is refused. Streams are
managed from the class page, and a stream reached through another class's URL is not found.

## Subjects

`subjects`: name and code (each unique in the school), category (`core`, `elective`, `optional`,
`co_curricular`), group, education levels and status.

`class_subject` links subjects to classes, each marked compulsory or optional. Saving a class's subjects replaces
the set. Every subject id is resolved within the school, so another school's subject is refused.

## Deleting

| Record | Can be deleted when | Otherwise |
|---|---|---|
| Class | It has never had an enrolment or class assignment, and no teacher is assigned to it | Make it inactive |
| Stream | It has never had an enrolment or class assignment | Make it inactive |
| Subject | It is not linked to any class and no teacher is assigned to teach it | Make it inactive |

Deleting a class also removes its (unused) streams and subject links. Classes, streams and subjects with history are
never deleted, so enrolment history always points to a real class. Inactive classes and streams accept no new
students but keep their history.
