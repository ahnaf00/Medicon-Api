# MediCon v1 endpoint guide

[Frontend plan](README.md) · [Workflows](workflows.md) · [Route definitions](../../routes/api.php) · [Controllers](../../app/Http/Controllers/Api) · [Request validation](../../app/Http/Requests/Api) · [Response resources](../../app/Http/Resources)

Prepend `/api/v1`. This inventory covers **108 method and path pairs** including four generated medical record routes. 106 are for clients. Ignore the older `routes.txt` snapshot, which still includes the removed triage endpoint.

- Unless marked public or internal, send a Sanctum bearer token. Every protected route also checks suspension. “Account” means the group has no extra role middleware. The caller's role, object ownership and workflow state still matter.
- GET inputs are query parameters. Use JSON for other inputs except the specified multipart forms. A suffix `?` means optional. `—` means no body or extra filters. Path parameters always come from server IDs.
- Results default to HTTP 200. Names like `data`, `record` and `user` identify top-level JSON fields. A **page** has `data[]` and `meta.current_page`, `meta.last_page`. Request `page=1` onward. Preserve filters when building the next request. `links`, `total` and `per_page` are not universal.
- **Page 20/50** means 20 by default, override via `per_page=1…50`. A single number means fixed page size. For URL query booleans use 1 or 0.
- The guide describes success contracts and selected failures. [Workflows](workflows.md) covers transitions, validation and recovery. Laravel's [policies](../../app/Policies) are authoritative.

## Guest and authentication

| Method and path | Input | Result |
|---|---|---|
| `GET /specialties` | — | `data[]` with name and doctorCount, including zero |
| `GET /doctors` | specialty?, online? | Page 20/50 of public doctors, alphabetical |
| `GET /doctors/{id}` | — | data = public doctor |
| `GET /doctors/{id}/slots` | date YYYY-MM-DD | doctorId, doctorName, consultationFee, date, slotDuration, slots[], note? |
| `GET /hospitals` | search? ≤100 | Page 20/50 of active hospitals |
| `GET /hospitals/{id}` | — | data = public hospital |
| `POST /auth/send-otp` | phone | message, demo in demo mode. 503 without delivery |
| `POST /auth/verify-otp` | phone, otp (six-character string) | isNewUser plus registration proof, restore offer or sign-in |
| `POST /auth/register` | phone, registration_token, role, name, role fields | 201 access_token, token_type, user, message |
| `POST /auth/login` | login (email or phone), password | Patient password sign-in, access_token, token_type, user, message |
| `POST /auth/restore-account` | restore_token | Sign-in, isNewUser=false |

## Account

| Method and path | Input | Result |
|---|---|---|
| `GET /user/me` | — | data = user with role profiles |
| `PUT /user/me` | Only supported changed fields | message, user |
| `POST /user/me/phone/send-otp` | New phone as phone | message, demo |
| `POST /user/me/phone/verify` | phone, otp | message, user |
| `POST /user/avatar` | Multipart avatar, JPEG/PNG/WebP ≤2 MiB | message, avatarUrl |
| `POST /user/me/deletion-code` | — | Non-admin with phone, message, demo |
| `DELETE /user/me` | otp in JSON body | Non-admin, message, purgeAt |
| `GET /user/me/export` | — | JSON download, filename in Content-Disposition |
| `POST /auth/logout` | — | message, revokes current token |

## Visits, calls and summaries

| Method and path | Caller and input | Result |
|---|---|---|
| `GET /appointments` | Own visits. when? upcoming/past, format? video/in_person, status?, patient_user_id?, from? and to? together | Page 20/50 of appointment resources |
| `GET /appointments/{id}` | Participant | data = appointment |
| `POST /appointments` | Patient. doctor_user_id, appointment_datetime, format, notes? ≤1000 | 201 message, **raw** appointment |
| `PATCH /appointments/{id}/reschedule` | Patient owner. appointment_datetime | message, appointment resource |
| `PATCH /appointments/{id}/cancel` | Participant | message, **raw** appointment |
| `PATCH /appointments/{id}/status` | Verified assigned doctor. status = in_progress/completed/no_show | message, appointment resource |
| `POST /appointments/{id}/call/consent` | Video participant. consent boolean | role, consent, live. 502 can mean saved but not applied live |
| `POST /appointments/{id}/call/token` | Video participant. Doctor must be verified, patient waits for start | token, url, room. Doctor request can start visit |
| `POST /appointments/{id}/call/end` | Verified assigned doctor | message, appointment resource |
| `GET /consultations/{appointmentId}/summary` | Participant | appointment, doctor, summary or null, chatSessionId or null |
| `PUT /consultations/{appointmentId}/summary` | Verified assigned doctor. chief_complaint, findings?, advice?, red_flags?, source?, publish? | 201 first save or 200 update. appointment, doctor, summary |
| `GET /consultations/{appointmentId}/transcript` | Assigned doctor or patient with published transcript-based summary | data = transcript. Missing transcript can be 404 |
| `POST /consultations/{appointmentId}/transcript/retry` | Verified assigned doctor, failed transcript | 202 data = transcript, or 409 |

## Verified doctor workspace

| Method and path | Input | Result |
|---|---|---|
| `GET /doctor/dashboard` | — | fees, time_metrics, earnings, today_appointments_count |
| `GET /doctor/presence` | — | isOnline, lastSeenAt |
| `POST /doctor/presence` | is_online boolean | isOnline, lastSeenAt |
| `POST /doctor/presence/heartbeat` | — | isOnline, lastSeenAt |
| `GET /doctor/availability` | — | Bare seven-row array, Sunday first |
| `PUT /doctor/availability` | schedule[] with day, startTime, endTime, isWorkingDay | message. Upserts supplied days |
| `GET /doctor/exceptions` | start_date? and end_date? together | Map by date with disabled[], added[] or empty array |
| `POST /doctor/exceptions/toggle` | date, time, type = disabled/added, action = add/remove | message |
| `GET /patients` | — | Page 20 of users with patientProfile, non-cancelled relationship |
| `GET /patients/{id}` | Patient **user** ID | data = user with patientProfile |

## Prescriptions, files and readings

| Method and path | Caller and input | Result |
|---|---|---|
| `GET /prescriptions` | Own. status? active/completed/cancelled, patient_user_id? | Page 20/50 of prescriptions |
| `POST /prescriptions` | Verified doctor. [Prescription form](workflows.md#prescriptions) | 201 message, **raw** prescription with items and tests |
| `GET /prescriptions/{id}` | Prescriber or patient | data = prescription resource with medicines |
| `GET /prescriptions/{id}/document` | Prescriber or patient | data = print model with doctor, patient, tests, medicines |
| `GET /prescriptions/{id}/download` | Prescriber or patient. format? pdf | PDF bytes, filename in Content-Disposition |
| `PATCH /prescriptions/{id}/items/{itemId}/explanation` | Verified prescriber. explanation (3–1000) and/or hidden boolean | data = refreshed prescription |
| `POST /prescriptions/{id}/void` | Verified prescriber. reason (3–500) | data = cancelled prescription |
| `GET /prescription-uploads` | Patient owner | uploads[] unpaginated |
| `POST /prescription-uploads` | Patient multipart. files[], title?, doctor_name?, issued_on?, notes? | 201 message, upload |
| `GET /prescription-uploads/{id}` | Patient owner | upload |
| `DELETE /prescription-uploads/{id}` | Patient owner | message |
| `GET /medical-records` | Own | Page 15, includes pages, omits labResults |
| `POST /medical-records` | Account multipart. files[] or file, notes? | 201 message, record |
| `GET /medical-records/{medical_record}` | Owner | record with pages and labResults |
| `DELETE /medical-records/{medical_record}` | Owner | message |
| `POST /medical-records/{id}/analyze` | Owner | 202 message, record. Poll detail |
| `GET /vitals` | Own | Page 20/50, latest loggedAt first |
| `POST /vitals` | Account. At least one of blood_pressure, pulse_rate, glucose_level, oxygen_saturation. logged_at? | 201 message, vital |
| `GET /medicines/search` | Account. q (2–100) | results[] with brandName, genericName, manufacturer, purpose, warnings, searchedAs |
| `POST /medicines/interactions` | Account. medicines[] of 2–20 objects with name ≤100 | disclaimer, pairs[] with pair, warning, severity, checked |

## Conversations and notifications

| Method and path | Caller and input | Result |
|---|---|---|
| `GET /chats` | Participant | Page 20 of direct conversations with latestMessage and unreadCount |
| `POST /chats` | Eligible pair. user_id of other participant | 201 created or 200 reused, conversation |
| `GET /conversations` | Own or claimable questions | Page 20 of questions with firstMessage, latestMessage, replyCount |
| `POST /conversations` | Account, intended for patients. department, subject?, doctor_user_id?, is_anonymous? | 201 message, conversation. Send body separately |
| `PATCH /conversations/{id}` | Asking patient before reply. body?, department?, is_anonymous? | message, conversation |
| `DELETE /conversations/{id}` | Asking patient before reply | message |
| `GET /conversations/{id}/messages` | Participant or eligible doctor | Page 50 oldest first. Marks incoming messages read |
| `POST /conversations/{id}/messages` | Participant or eligible doctor. body ≤5000 | 201 message, data = sent message |
| `PATCH /conversations/{id}/messages/{messageId}` | Participating sender. body ≤5000 | message, data = edited message |
| `GET /notifications` | Own | Page 20, meta.unread_count |
| `GET /notifications/unread-count` | Own | unreadCount |
| `POST /notifications/read-all` | Own | message |
| `POST /notifications/{id}/read` | Own, string ID | data = notification |

## Symptom search and assistants

| Method and path | Caller and input | Result |
|---|---|---|
| `POST /symptom-search` | Account. query ≤500 | specialty, matchedSpecialty, urgency, redFlag, source, doctors[] |
| `POST /ai/chat` | Account. message ≤2000, session_id? general only | 201 sessionId, message object, redFlag. Read redFlag on 503 too |
| `GET /ai/sessions` | Own | Page 20 with appointmentId and latestMessage |
| `GET /ai/sessions/{id}/messages` | Owner | Page 50 oldest first. Each has role and content |
| `POST /ai/consultation-chat` | Patient of completed visit with published summary. appointment_id, message ≤2000 | Server-sent events, or JSON error before stream starts |

## Administration

All rows require the admin role. Reasons for rejection, suspension and hiding a hospital require 5–500 characters. Search strings `q` have a 100-character cap.

| Method and path | Input | Result |
|---|---|---|
| `GET /admin/overview` | — | users, doctors, visitsToday, visitsByDay, transcripts, jobs, ai, generatedAt |
| `GET /admin/summary` | — | doctors with pending, verified, rejected counts |
| `GET /admin/users` | q?, role?, status? active/suspended/pending/deleted | Page 20 |
| `GET /admin/users/{id}` | — | data with suspension, purgeAt, visits, doctor |
| `POST /admin/users/{id}/suspend` | reason | message. Cancels scheduled visits |
| `POST /admin/users/{id}/reactivate` | — | message |
| `GET /admin/doctors` | status? pending (default)/verified/rejected/all, q?, online? | Page 20, no total |
| `GET /admin/doctors/{id}` | Doctor user ID | data with credential, review and visit fields |
| `POST /admin/doctors/{id}/approve` | — | message, data |
| `POST /admin/doctors/{id}/reject` | reason, pending only | message, data |
| `GET /admin/visits` | from?, to? inclusive clinic dates, status? | Page 30, today by default, ≤31 days |
| `GET /admin/visits/{id}` | — | data with bookedAt, startedAt, endedAt, hasPrescription, transcriptStatus |
| `GET /admin/hospitals` | q?, status? active/hidden/all | Page 30 |
| `GET /admin/hospitals/{id}` | — | data with isActive, deactivatedAt |
| `POST /admin/hospitals` | [Hospital fields](../../app/Http/Requests/Api/Admin/HospitalRequest.php) | 201 message, data |
| `PUT /admin/hospitals/{id}` | Same required fields as create | message, data |
| `POST /admin/hospitals/{id}/deactivate` | reason | message, data |
| `POST /admin/hospitals/{id}/reactivate` | — | message, data |
| `GET /admin/audit-log` | target_id?, target_type? user/hospital/visit used only with ID | Page 30, no total |
| `GET /admin/system/ai-usage` | — | days, features, today, countingSince, retentionDays |
| `GET /admin/system/transcripts/failed` | — | Page 30 with canRetry, id, visitId |
| `POST /admin/system/transcripts/{id}/retry` | Transcript ID | 202 message, status |
| `GET /admin/system/failed-jobs` | — | Page 30 with job, queue, error, failedAt and UUID as id |
| `POST /admin/system/failed-jobs/{uuid}/retry` | Job UUID | 202 message |
| `DELETE /admin/system/failed-jobs/{uuid}` | Job UUID | message |

## Internal only

The transcriber service owns these routes. Exclude both from client libraries and keep the service credential off devices and browsers.

| Method and path | Purpose |
|---|---|
| `POST /internal/transcriber/rooms/{room}/chunks` | Audio ingestion |
| `POST /internal/transcriber/rooms/{room}/complete` | Recording finalization |
