# Account notices

Messages from an administrator to a student about their own account (#32, #62). A notice has a title, a plain-text body, a category (`informational`, `academic`, `payment`, `account`) and a status. A notice can also go to every student of one course or to all students; only the ones placed on a single student's account are shown in the Student Portal today.

## States

| Status | Meaning | Student sees it |
| --- | --- | --- |
| `draft` | Written, not sent | No |
| `published` | Live from `publish_at` until `expires_at`. Before `publish_at` it is "scheduled", after `expires_at` "expired" | Only while live, as an active notice |
| `unpublished` | Withdrawn by an administrator. Can be published again | No |
| `resolved` | The matter is dealt with. Can be published again if it comes back | Yes, as history (`GET /api/student/notices?state=resolved`) |
| `archived` | Final. Kept for the record, never deleted | No |

Moves, all by an administrator (`admin.manage`) and each audited with an optional reason:

- publish: draft, unpublished or resolved to published
- unpublish: published to unpublished
- resolve: published to resolved (`notice.resolved`). A scheduled notice that nobody can see yet is refused (`NOT_YET_LIVE`)
- archive: any state except archived

Anything else is `INVALID_TRANSITION` (409). Once a notice has been live only its expiry can change; to change the wording, archive it and write a new one. Archived notices are listed with `status=archived` and can be read with `GET /api/admin/notices/{id}`. A notice that went out, or that concerns payment or the account, cannot be deleted (`NOTICE_PROTECTED`, 409). The Notices screen follows the server's `protected` flag: it offers **Delete**, after a confirmation, only for a notice that was never published and is not about payment or the account (a draft written by mistake). Everything else can only be archived.

`resolved_at` on an administrator's notice is the time it was resolved. It is stored in `unpublished_at`, so no migration was needed.

## Students

`GET /api/student/notices` lists the signed-in student's live notices, newest first. It depends on no course, so a student whose course access is paused or restricted can still read why. A deactivated account cannot use the portal at all. The list is built from the signed-in account, so another student's notices cannot be asked for.

## Events

`notice.created`, `notice.updated`, `notice.published`, `notice.unpublished`, `notice.resolved`, `notice.archived`, `notice.deleted` (see [AUDIT.md](./AUDIT.md)).
