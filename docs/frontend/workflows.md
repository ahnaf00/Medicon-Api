# How the MediCon screens should behave

[Frontend plan](README.md) · [Endpoint guide](api.md) · [Feature tests](../../tests/Feature)

The rules below come from Laravel. UI recommendations, including refresh intervals, are proposed defaults. An ID in a route describes what to fetch. The server decides who can see it.

## Session and onboarding

```mermaid
flowchart TD
  A[Phone] --> B[Send and verify code]
  B -->|accountDeleted| C[Offer restoration until purgeAt]
  C -->|explicit confirmation| D[Restore with restore_token]
  B -->|isNewUser| E[Choose role and register with registration_token]
  B -->|access_token| F[Load GET /user/me]
  D --> F
  E --> F
  F -->|patient| G[Patient home]
  F -->|doctor| H{doctorProfile.verificationStatus}
  H -->|verified| I[Doctor workspace]
  H -->|pending or rejected| J[Review status and profile]
  F -->|admin| K[Admin workspace]
```

1. Accept Bangladesh mobile numbers. [PhoneNumber](../../app/Support/PhoneNumber.php) normalizes local 01, 880 and +880 forms, allowing operators 013–019. Keep the field as text. Convert Bangla digits to ASCII if offering a localized keyboard.
2. Send the phone, then verify the same phone and a six-character `otp` string. The code expires after five minutes. A new send replaces the previous code. Three wrong checks exhaust it and the **next** check returns 429. The service currently sends no SMS. Only isolated demo setups should display the demo response. Never embed a demo code in a client.
3. Handle `accountDeleted` **before** treating `isNewUser:false` as success. A one-use restore token lasts 10 minutes. Show the server's purgeAt, let the user decline, and request another code if the proof expires. A new phone gets a 15-minute registration token bound to that phone. Keep proofs in memory. A registered, active account gets a bearer token.
4. Register with name (≤255), phone, registration_token and role patient or doctor. Email and password (≥6 if supplied) are optional. Use the exact specialty string from `/specialties`. Create admins with the server command.
5. After login, registration, restore or app restart with a saved token, load `GET /user/me` and read **data**. Auth payloads contain only partial users. Store the active account ID and role together. Check suspension before rendering role screens. Unknown role or missing doctor profile should show a recovery screen. Prompt rejected doctors with their own rejectionReason. Profile edits have no automatic resubmission endpoint. Refresh on resume or user action.
6. Keep the intended doctor and date across sign-in. Recheck the slot when the patient returns. Discard the intent on account switch or an incompatible role.

| Form | Registration | Later edits via PUT /user/me |
|---|---|---|
| Patient | Optional date_of_birth, gender (male/female/other), blood_group, height_cm, weight_kg, allergies, chronic_conditions | name, date_of_birth before today, gender, blood_group, emergency_contact, address. Height, weight, allergies and chronic conditions have **no update path here** |
| Doctor | Required specialty, qualification and bmdc_registration_no (≤30, contains a digit). Optional hospital_name and nonnegative consultation_fee | name, specialty, qualification, experience_years (0–60), consultation_fee, bio, hospital_name and BMDC number unless already verified and populated |
| All | Email if supplied must be unique | No email/password change here. Change phone through the separate two-step flow. Read the **user** field after a successful edit |

Submit only writable fields. Disable profile controls that the server would silently ignore. Use the verified number flow for phone changes. For deletion confirm cancelled scheduled visits and sign-out across devices, offer export first, request a deletion code, then send the OTP in the DELETE body. Use the 30-day restoration window shown by the server. Restoration does not recreate cancelled visits. Admin self-deletion is unavailable.

Sources include [AuthController](../../app/Http/Controllers/Api/AuthController.php), [registration](../../app/Http/Requests/Api/Auth/RegisterRequest.php), [profile editing](../../app/Http/Requests/Api/Auth/UpdateProfileRequest.php), [OTP service](../../app/Services/PhoneOtpService.php) and [account lifecycle](../../app/Services/AccountDeletionService.php).

## Directory and booking

**Use the doctor's user ID** from `doctor.id` for detail, slots, booking and opening chats. The nested `doctorProfile.id` is a different key. Apply the same distinction to patient user IDs. Public doctors contain id, name, role, avatarUrl and doctorProfile. Keep this view separate from private user records.

- Directory browsing is alphabetical. It supports specialty and online filters. A text filter over one page misses doctors. If name search is required, add a backend filter. Online presence and a bookable slot are separate signals.
- Symptom search requires sign-in. Use server order, including the fallback to General Medicine when matchedSpecialty is false. [Ranking](../../app/Services/DoctorRankingService.php) weights availability over 14 days at 46%, completed visits at 27% and experience at 27%. The directory omits nextAvailableAt and completedConsultations. A null nextAvailableAt does not rule out a later slot.
- Show `redFlag.message` prominently when present, including on errors in general chat. Handle `urgency=emergency` even without redFlag. A fallback with null urgency means no urgency assessment. Do not hide these states when the result list is empty.
- Hospitals accept search by text, with optional coordinates in responses. Provide a list and phone action, with map pins only for complete coordinates. No server distance ordering or location-based dispatch route exists.

### Selecting a slot

1. Compute calendar days in the configured clinic timezone (default Asia/Dhaka). Request YYYY-MM-DD from today through **today + 29**, inclusive. An empty slots array can include a note. Server defaults are Sunday–Thursday 09:00–17:00 with 30-minute slots. Render the returned list so overrides and days off work.
2. Show `slot.time` in clinic time. Select only `available && datetime > now`. The boolean reflects occupancy and can be true for an elapsed slot. Use the original UTC `slot.datetime` as `appointment_datetime`. Store date-only fields like birth date separately from instants.
3. Submit `doctor_user_id`, `appointment_datetime`, `format` (video or in_person) and optional notes. Disable repeat submission. A 422 on the time can indicate a lost slot or overlapping visit. Keep notes and format, reload availability and offer a different time. If the response is lost, check upcoming visits before retrying.
4. On 201 read `appointment.id`, then fetch `GET /appointments/{id}`. Create and cancel return database-shaped records. Detail returns `data.datetime`, `data.format` (in-person or video), participant resources and hasSummary. The list uses the same resource. Invalidate the slot day, upcoming and past lists, plus the doctor calendar when active. On reschedule invalidate both days.
5. `when=upcoming` means scheduled or in_progress, even if overdue. For a doctor day view, send paired offset-aware `from` inclusive and `to` exclusive. For 4 Jan 2027 in Dhaka this is `2027-01-03T18:00:00Z` through `2027-01-04T18:00:00Z`. Admin visit filters instead use inclusive calendar dates.

### Visit actions

| State | Actions | Server boundary |
|---|---|---|
| scheduled | Patient move or cancel | Strictly more than 60 minutes before original start. Exactly 60 is too late |
| scheduled | Assigned doctor cancel, start, mark no-show | Start from 15 minutes early through 120 minutes late. No-show from the scheduled time |
| scheduled | Patient wait for video | A patient token request before start returns 409. Recheck detail while visible |
| in_progress | Doctor writes draft, issues prescription, ends consultation. Participants can rejoin video | No reschedule or cancellation. Use call/end for video to close the room |
| completed | Doctor may write, publish and prescribe. Patient can read shared content | Respect publication and transcript rules below |
| cancelled, no_show, expired | Read-only history, offer fresh booking | Do not attempt to reopen with PATCH |

[AppointmentLifecycle](../../app/Services/AppointmentLifecycle.php) and [scheduled commands](../../routes/console.php) expire unstarted visits after the late window and complete stale active visits after four hours. The scheduler checks every five minutes. On 409 refetch detail and explain the returned state. Avoid treating a local countdown as proof of a transition.

### Doctor calendar and availability

Show dashboard aggregates alongside independently loaded visits. Dashboard fees may be decimal strings and earnings are based on paid billings. There is no checkout route. The weekly editor receives a bare array with numeric IDs or temporary IDs like `tmp-0`. Key edits by English day name. Save `schedule` with at most seven rows. Format times as `09:00 AM`, enforce end after start for working days, and map errors such as `schedule.2.endTime` to that row. Translate the labels only.

For exceptions request both dates. Normalize an empty array to an empty map. Added or disabled times use 12-hour labels in the result. Reload exceptions and affected slots after each mutation. Toggling an exception does not cancel existing appointments. While explicitly online and foregrounded, send a heartbeat about every two minutes. Public presence goes stale after five minutes. On resume refresh and reconcile the toggle. Admin counts currently use the raw online flag.

## Video, transcript and publication

Use an explicit join screen in both clients. Request camera/mic permissions before spending a doctor token request, because **issuing the token can start the visit**. A doctor disconnect and ending a visit are distinct actions.

**Recording indicator.** Subscribe to the [transcriber](../../tools/transcriber/agent.py) participant with identity `medicon-transcriber`. Exclude it from human tiles. Read its initial attributes on join and subsequent updates. Show recording only while its [recording attribute](../../tools/transcriber/medicon_transcriber/session.py) equals the string `"true"`. Consent describes permission. The agent reports actual recording. If the signal becomes unavailable, show an unknown state until synchronized.

1. Offer recording consent to each participant before joining. POST a boolean including explicit refusal. Joining without recording is supported. Consent can change while scheduled or in progress. The transcriber expects both people to agree. Reflect the LiveKit consent attributes, which are strings, and the configured propagation grace (default 2 seconds). A 502 during a change can mean the choice was saved but the room update failed. Show that uncertainty and offer retry or leave.
2. The doctor requests a token first. Connect the appropriate LiveKit client with the returned url and token. The patient can join after in_progress. Request a fresh token for re-entry. The join token lasts ten minutes. Keep it ephemeral. Expose local mute/camera controls, reconnect and leave. Only the assigned verified doctor ends via the API. A 502 on end requires a visible retry and visit refresh.
3. After completion, the doctor can load the transcript. Handle 404 (none), awaiting_call, recording, transcribing, summarizing, ready, skipped (no_consent or no_audio), failed. Poll only while visible and processing. Retry failed work once per user action, then handle 202 or a stale 409. Allow manual notes when there is no recording.
4. The doctor reviews segments and optional draftSummary. PUT the **complete** note on each save. Required chief_complaint ≤2000, optional findings and advice ≤5000 each, red_flags up to 10 strings ≤300 each. Omission clears optional text/flags. Use source doctor_note or transcript, the latter only for a ready transcript. Serialize autosaves and wait for the last save before sharing.
5. Publish only after completion with `publish:true`. Publication persists on subsequent saves. Explain that further edits are visible to the patient. The first publish triggers a notice. A patient can get 200 with summary null even when the doctor has a draft. Read transcript as patient only when the published summary source is transcript. Consultation chat requires a published summary and completed visit, including manual notes.

See [call orchestration](../../app/Http/Controllers/Api/ConsultationCallController.php), [transcript pipeline](../../app/Services/ConsultationTranscriptPipeline.php), [policy](../../app/Policies/AppointmentPolicy.php) and [summary controller](../../app/Http/Controllers/Api/ConsultationController.php).

## Prescriptions

Keep three different views. The issued prescription is the clinical record, the document is a print projection, and a patient-uploaded scan is a private file with its own ID. No scan-to-prescription conversion is exposed.

- Start the composer from a verified doctor's in-progress or completed visit. An existing non-cancelled relationship is enough to view the patient but **insufficient to prescribe**. Pass the appointment ID whenever linked to a visit, although the API allows an omitted ID for an eligible pair. Show existing prescriptions filtered by patient_user_id and match appointmentId. A duplicate visit returns a 422. Do not bypass this by stripping the visit ID.
- Require patient_user_id, diagnosis_summary (≤2000) and at least one medicine. Each line needs medicine_name (≤255), dosage (≤100) and integer duration_days ≥1. Optional instructions ≤255, route, dosage_schedule and dose_quantities. Use morning/noon/night keys, with time strings such as "08:00". Only send amounts (0.25–10) for populated schedule slots. See [allowed routes and validation](../../app/Http/Requests/Api/Prescriptions/StorePrescriptionRequest.php). Allow tests[] with name and optional instructions, advice ≤2000 and follow_up_date from today in clinic time.
- On 422 with allergyConflicts, show the server warnings beside the matching lines. Require explicit prescriber review before submitting allergy_acknowledged=true. Reset that decision when the patient or medicines change. Preserve indexed validation paths such as `medicines.1.dose_quantities.morning`. Interaction lookup is a limited heuristic. Display its disclaimer and distinguish unchecked from checked.
- On creation use `prescription.id` to fetch the canonical resource with medicines. The initial result contains raw items. Explanations may appear later. Respect explanationSource, explanationHidden if present and null explanation. The prescriber can edit/hide explanations. Use dosePattern or document pattern as supplied. Download PDF via an authenticated binary request, handle JSON errors before opening and revoke temporary browser object URLs.
- Render active, completed and cancelled distinctly. Voiding requires a reason and clears appointmentId. Keep voidReason and the replacement links. A matching cancelled prescription can be replaced once by the same prescriber for the same patient and visit using replaces_prescription_id. Never convert a failed save into an unlinked duplicate.

See [prescription policy](../../app/Policies/PrescriptionPolicy.php), [controller](../../app/Http/Controllers/Api/PrescriptionController.php), [item fields](../../app/Http/Resources/PrescriptionItemResource.php) and [document](../../app/Http/Resources/PrescriptionDocumentResource.php).

## Private records and vitals

**File picker** → preview, reorder and remove → multipart `files[]` in page order → upload progress → detail. Both reports and paper prescriptions accept 1–10 PDF/JPEG/PNG files, ≤10 MiB each. Avoid HEIC-only inputs. Confirm proxy and PHP total request limits separately. Show interrupted/413 errors and preserve selected files while the form is open. Reconcile with the list after an ambiguous timeout. No resumable upload route exists.

- Reports accept notes ≤2000. Upload returns record. Analysis is a **second action**. POST analyze once, accept 202 and read the returned record. Poll GET detail with backoff while processing. Handle pending, processing, completed, failed. Repeated starts within five minutes of a processing update are suppressed. Offer an explicit retry when failed or stale. Keep the original available. Detail includes labResults. Preserve values as received, including non-numeric text, units, reference text and unknown flags.
- Paper prescriptions require the patient role. Optional title and doctor_name ≤150, issued_on ≤ clinic today and notes ≤2000. Their list is unpaginated and does not provide analysis.
- Open the absolute signed page URL as supplied. Both resources issue 15-minute links. On expiry refresh the owning detail and retry once. Keep query signatures out of logs and analytics. Do not forward the API bearer token to file hosts. A doctor viewing a patient profile has no route for that patient's private uploads or vitals.
- Readings require at least one field. Server validation accepts blood_pressure as SYS/DIA (60–260 over 30–160, first larger), pulse_rate as an integer 30–220, glucose_level as 1–35 **mmol/L**, oxygen_saturation as an integer 50–100%. These are input limits. Avoid deriving health classifications from them. Send logged_at as UTC, after 2000-01-01 and no more than five minutes ahead, or omit for now. There is no edit/delete operation. Reverse the server's newest-first order for a chronological chart and preserve gaps where a metric was omitted.

See [record fields](../../app/Http/Resources/MedicalRecordResource.php), [upload policy](../../app/Policies/PrescriptionUploadPolicy.php) and [vital rules](../../app/Http/Requests/Api/Vitals/StoreVitalRequest.php).

## Messaging and notifications

| Experience | Creation and access | Resume and failure |
|---|---|---|
| Direct conversation | POST /chats with other user_id. A scheduled, in_progress or completed visit qualifies. Reuses an existing pair | Use returned conversation.id for messages. Read unreadCount on the direct list |
| Question | POST /conversations with exact department, optional subject ≤255, doctor_user_id and is_anonymous. Then POST body to its messages | Keep conversation.id after step one. If step two fails, fetch the thread and retry only the missing body. A verified matching doctor can claim an open question with their first answer. Refresh on 409 or 403 |
| General assistant | POST /ai/chat with message and optional session_id. Returns one JSON reply. On 503 no new turn is saved | Read message.content and sessionId. Preserve redFlag on 503. Session history includes both kinds of assistant session |
| Consultation assistant | POST /ai/consultation-chat with message and appointment_id. Patient only, completed and published | Route from session.appointmentId or summary.chatSessionId. Fetch session messages after interruption before offering another send |

Human threads share `/conversations/{id}/messages`. Loading any page marks **all** incoming messages in the thread read. Avoid background prefetch. Fetch the last page after learning last_page for long threads, merge by ID and handle a new page appearing. Messages are oldest first. Use fromPatient for alignment when the sender is hidden. For an anonymous question the doctor can receive null patient and sender fields. Never reconstruct the identity from cached data. Keep the original question's edit/delete action on the question route before the first reply. Use message editing for the sender's other messages.

**Streaming contract.** Use a POST-capable streaming client, for example Fetch with a readable response body in Vue and a streamed response with incremental UTF-8 decoding in Flutter. Check HTTP status and Content-Type first. Combine partial lines and split events on blank lines. Network chunks can split a Bangla character or contain multiple events. Parse each data field as JSON.

| Event | Fields | Action |
|---|---|---|
| session | sessionId | Save for history lookup |
| redFlag | code, message | Surface immediately, even if the following event is error |
| delta | text | Append to one provisional answer |
| done | messageId | Reconcile the provisional answer with the saved one |
| error | message | Stop loading, retain warning, reload history |

There is no final sentinel. An unexpected close before done/error is indeterminate. The server saves the user message before streaming and can save partial output with an interruption marker. Do not auto-replay. Configure the proxy to stream without buffering and allow enough time for the controller's 85-second execution window. Test the deployed path.

**In-app inbox.** Store notification IDs as strings. Keep read state separate from conversation read state. Mark notices read through their endpoint, then update the badge. Resolve only known targets after authentication. Missing or inaccessible targets should fall back to the inbox.

| kind | target field | Destination |
|---|---|---|
| chat_message, question_answered | conversation_id | Direct thread or Q&A |
| report_ready, report_failed | record_id | Report detail |
| visit_reminder, visit_cancelled, summary_shared | appointment_id | Role-appropriate visit or summary |
| account_reviewed | status | Refresh current user and role gates |

See [conversation policy](../../app/Policies/ConversationPolicy.php), [chat stream](../../app/Http/Controllers/Api/ConsultationChatController.php), [notifications](../../app/Services/InAppNotifier.php) and [stream tests](../../tests/Feature/ConsultationChatTest.php).

## Administration

Use the dedicated admin endpoints and view models. Keep admin visits read-only and omit clinical notes, prescriptions, chat bodies and audio. Build a list/detail pattern with filters in the URL except for sensitive search terms. Invalidate counts, the selected record and the audit list after actions.

- Overview contains daily aggregates, failed work and usage counts. The lighter summary supplies doctor approval counts. Doctor lists default to pending. Send status=all for the directory. Review credentials separately from account suspension. Reject only pending applications. Approval can also revisit a rejected registration. On 409 refresh the record.
- Suspending a user signs them out and cancels scheduled visits. Preview counts, require a reason and confirm. Disable for self and other admins. Reactivating does not rebook visits. The deleted filter shows accounts awaiting purge.
- Hospital create/edit requires name, address, emergency_phone and is_24_7. Coordinates must be supplied together. Hide with a reason or reactivate. Audit entries use target_type and target_id together.
- Retry a transcript using **transcript id** from the failed list when canRetry is true. Doctor retry paths instead use **appointment ID**. Failed job actions take a UUID. Confirm discard separately. A 202 indicates queued work. Refresh before declaring recovery.
