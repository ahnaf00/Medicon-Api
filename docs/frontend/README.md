# MediCon frontend plan

**Start with one complete visit across the two clients.** A patient signs in on Flutter, selects a doctor and books an in-person visit. The doctor sees it in Vue, starts it, writes a draft, completes the visit and shares the summary. The patient opens the notification and reads the summary. This exercises identity, scheduling, two roles, privacy and refresh behavior without waiting on video or transcription.

| Development resource | Use it for |
|---|---|
| [Endpoint guide](api.md) | Look up all 108 method/path pairs, inputs, caller restrictions, pagination and response keys |
| [Screen workflows](workflows.md) | Implement forms, status transitions, edge cases and failure recovery for each feature |
| [Shared JSON examples](fixtures.json) | Mock 23 requests and responses in Flutter and Vue tests, including 401, 403, 409 and 422 |
| [Laravel feature tests](../../tests/Feature) | Resolve what the backend actually accepts when a requirement is unclear |

## What already exists

This analysis covers commit `035cc2e`. The [locked dependencies](../../composer.lock) include Laravel 13.35, Sanctum 4 and Spatie roles. Laravel exposes [versioned routes](../../routes/api.php), a [welcome page](../../routes/web.php) and prescription PDF templates. [package.json](../../package.json) has Vite and Tailwind tooling. There is no Vue application or Flutter project in this checkout. The Expo configuration in the root README describes an earlier client.

| Route-level access | Operations | Client implications |
|---|---:|---|
| Public | 11 | Directory, slots, hospitals and authentication |
| Authenticated account | 47 | Includes participant and ownership checks. Some features intended for patients lack patient-only middleware |
| Patient | 6 | Booking, moving visits and uploaded paper prescriptions |
| Verified doctor | 17 | Schedule, dashboard, patient directory, clinical writes and video end |
| Admin | 25 | Approval, directory management, accounts, visit metadata, system health and audit |
| Transcriber service | 2 | Exclude these from both apps |

Laravel owns authorization and clinical state. Use role gates for navigation and handle server refusals on every action. Keep admin records separate from patient and doctor views. The data relationships that matter for navigation are below.

```mermaid
flowchart LR
    P[Patient user] --> A[Appointment]
    D[Doctor user] --> A
    D --> W[Weekly hours and exceptions]
    A --> S[Summary]
    A --> T[Transcript and segments]
    A --> R[Linked prescription]
    R --> I[Medicines and tests]
    P --> F[Private reports and paper scans]
    P --> V[Own readings]
    P --> C[Direct thread or question]
    D --> C
    C --> M[Human messages]
    A --> X[Patient consultation chat]
```

## Recommended screen map

Both apps should support patient and doctor journeys. I recommend putting administration in Vue first because the existing admin operations center on tables, filters and review. That platform split is a product recommendation. The API permits a future mobile admin client.

| Area | Flutter | Vue 3 |
|---|---|---|
| Guest | Browse doctors, specialties and hospitals, doctor detail, select day, sign in before booking | Public home and shareable doctor/hospital detail routes. Keep selected date through login |
| Identity | Phone, code, role selection, registration, account restoration, pending/rejected review | Same flow with route guards and return destination |
| Patient | Bottom navigation for Home, Find care, Visits, Records and Inbox. Profile from the header | Patient workspace with upcoming visits, booking, summary and document views, readings and inbox |
| Doctor | Today, Visits, Patients, Inbox and More. Put availability, presence and profile in More | Day/week calendar, patient panel, consultation workspace with notes and prescribing, availability and inbox |
| Video | Pre-join, permission states, fullscreen call, reconnect and review | Pre-join, device selection, room, notes alongside call and post-call review |
| Admin | Initially guide an admin sign-in to the web portal. Do not display a patient home | Overview, approvals, users, hospitals, read-only visits, system health and audit log |

Keep both layouts usable at narrow widths. Provide English and Bangla labels, scalable text, keyboard navigation, explicit units and text alongside status colors. Translate display labels, preserve enum values and distinguish server text from UI translations. Design for slow connections, missing avatars, empty lists and offline transitions. Avoid retaining sensitive content for offline use by default.

## Client architecture

Use two separately buildable projects, for example sibling directories `Medicon-Mobile` and `Medicon-Web`. Keep the API as the source of truth for examples and future OpenAPI schemas. Share the same contract and acceptance cases. Dart and TypeScript should have their own idiomatic view models.

| Responsibility | Flutter recommendation | Vue recommendation |
|---|---|---|
| Routing | go_router, role-aware redirects, separate tab stacks | Vue Router, nested role layouts, lazy feature routes and auth guard |
| Server data | Riverpod async providers keyed by account, query and IDs. Dispose inactive polling | TanStack Query for Vue for remote data and invalidation. Pinia for session and UI state |
| Transport | Dio for JSON, multipart, bytes and streaming. OS-protected credential storage | TypeScript HTTP wrapper over Fetch, FormData, Blob and readable streams. Use XHR for upload progress if needed |
| Models | Typed DTOs with json_serializable, explicit adapters, sealed auth and error states | Typed DTOs with runtime parsing at boundaries, discriminated unions for auth and streaming |
| Device integration | Flutter LiveKit SDK, file picker, camera permissions, app lifecycle | LiveKit browser SDK, accessible media controls, file inputs, visibility and navigation hooks |
| Tests | Unit and widget tests, integration_test against disposable data | Vitest and component tests, Playwright for multi-role browser flows |

Mirror feature folders in `lib/features/` and `src/features/` for auth, directory, visits, consultations, prescriptions, records, inbox and account. Keep doctor schedule and admin separate. Within each feature place the API service, response adapters, state and screens together. Only transport, session, formatting, design components and error handling need to be shared across features.

### Transport and session decisions

- Use a configurable origin plus `/api/v1`. Send `Accept: application/json` and `Authorization: Bearer <token>` for protected requests. Use the multipart library to set boundaries. Give PDF, export and streaming responses dedicated readers. Check for JSON error bodies on all of them.
- The [current auth controller](../../app/Http/Controllers/Api/AuthController.php) issues personal access tokens. [Sanctum](../../config/sanctum.php) defaults to 43,200 minutes (30 days). There is no refresh endpoint. On protected 401, stop polling and streams, clear per-user caches and request sign-in once. On network failure keep the session and show retry. On logout call the server and clear client state, including media, on all exit paths. Surface failed remote revocation.
- Flutter can use this contract directly. For a Vue prototype use a memory-only bearer token and require sign-in after reload. Avoid storing tokens in web storage per [OWASP guidance](https://cheatsheetseries.owasp.org/cheatsheets/HTML5_Security_Cheat_Sheet.html#local-storage).
- For persistent first-party web sessions, budget a Laravel change. Prefer a same-origin deployment and [Sanctum SPA authentication](https://laravel.com/php/docs/13.x/sanctum#spa-authentication). [Bootstrap](../../bootstrap/app.php) does not enable stateful API middleware. Add session sign-in for all successful auth branches, session regeneration, CSRF initialization and headers, cookie-aware logout, and suspension/deletion invalidation tests. Keep the bearer flow for mobile. A client-side cookie switch alone will not implement this.
- The framework CORS defaults here cover api/* and sanctum/csrf-cookie with wildcard origins, credentials disabled and no exposed headers. During Vue development proxy API and file routes through one origin. For split origins test preflight, allowed origins, cookies if adopted, visibility of Retry-After and Content-Disposition, and access to signed /private-files URLs. A phone must be able to reach the configured API and file hosts. Device localhost is not the developer machine.
- Scope cache keys by account ID, role and resource, then filters and page. Keep public doctor, private user, doctor-facing patient and admin user records separate. Never merge a private object into a public cache. Discard previous-user results that arrive after sign-out. Exclude credentials, private URLs, health information, chat bodies and exports from logs, crash reports and browser analytics.

### Data that needs an adapter

| Example | Decision for both clients |
|---|---|
| /user/me returns data, update returns user, login returns a partial user | Hydrate from GET /user/me. Represent new phone, restore and signed-in as distinct outcomes |
| Create appointment returns appointment.appointment_datetime and in_person. Detail returns data.datetime and in-person | Use a minimal create receipt and refetch by ID. Use one domain format and an explicit writer |
| Public hospital and vital IDs are strings. Admin hospital IDs and most user IDs are numbers | Normalize keys at the boundary. Keep notification and job UUIDs opaque. Send numeric user IDs in writes |
| hasSummary, nextAvailableAt, explanationHidden and draftSummary can be omitted | Preserve unknown vs false, hidden and null. Derive available actions from role and current detail |
| Query, request and response naming varies | Avoid global snake/camel conversion. For instance, schedule writes use startTime while presence writes use is_online |
| Short pages, unpaginated uploads, raw schedule arrays and custom admin metadata | One adapter per response family. Use meta.last_page for paginated lists and retain filters |

### Error recovery and traffic

| Result | UI behavior |
|---|---|
| 400 or 422 | Keep input. Show field errors from errors[key][] including indexed keys, then a message fallback. Handle OTP, slot and allergy failures specifically |
| 401 or 403 | Sign in again on protected 401. On 403 distinguish pending, suspended, role mismatch and inaccessible resource. Avoid logout loops |
| 404 or 409 | Refetch stale visit, thread or admin state. Missing transcript is a valid empty state |
| 413 or interrupted upload | Explain file limits. Reconcile before retry |
| 429 | Pause relevant requests. Honor Retry-After when available and back off if absent |
| 5xx or timeout | Keep unsent work in memory. Retry safe reads with limits. Check current server state before repeating writes. Preserve any redFlag |

[Rate limits](../../app/Providers/AppServiceProvider.php) include 60 protected requests/minute per user and a shared 10/minute for AI routes including session reads and certain retries. Public auth has 6/minute per IP plus phone limits of 3 sends and 10 verification attempts per 10 minutes. Separate password lockout starts after five failed attempts for 15 minutes.

For a first polling budget, refresh one active thread every 10 seconds, one waiting visit every 10 seconds, unread count every 60 seconds and opted-in presence every 120 seconds. That is about 14 requests/minute if all run together. Poll only the visible detail, deduplicate across tabs, slow down on inactivity, and refresh on resume. No client push registration or human-chat subscription endpoint is present. Opening a thread marks messages read.

## Backend work to prioritize

| Priority | Evidence and impact | Acceptance criterion |
|---|---|---|
| Before live sign-in | [PhoneOtpService](../../app/Services/PhoneOtpService.php) only issues a fixed demo code. With demo off, sending returns 503. Doctors and admins cannot sign in by password | Integrate real SMS and one-time codes for login, registration, phone changes and deletion. Enforce demo-off in production. Test expiry, resend, throttling, purpose binding and delivery failure |
| Before real booking | A synthetic suspended, verified doctor still appeared in GET /doctors and had available slots. [User scope](../../app/Models/User.php) checks role and verification. [Ranking](../../app/Services/DoctorRankingService.php) has its own filter. The public client has no account status | Exclude suspended accounts consistently in directory, counts, recommendations, slots, booking, moving and targeted questions. Cover suspend between selection and submit |
| Before real records | Booking serializes a raw doctor and profile including internal account fields. Appointment and prescription resources embed [UserResource](../../app/Http/Resources/UserResource.php). [AppointmentController](../../app/Http/Controllers/Api/AppointmentController.php) and [PrescriptionController](../../app/Http/Controllers/Api/PrescriptionController.php) also vary write response shapes | Define a field allowlist per viewer, use dedicated response resources, test exclusions and keep existing clients compatible during changes |
| Before patient profile editing | [Registration](../../app/Http/Requests/Api/Auth/RegisterRequest.php) accepts allergies, chronic conditions, height and weight. [Updates](../../app/Http/Requests/Api/Auth/UpdateProfileRequest.php) omit them. Allergy checks read stored data | Define correction and clearing rules. Test a profile edit through to a subsequent prescription warning |
| Before enabling all roles | Record uploads, vitals, assistant and question creation use general account middleware. Thread edits and individual message edits have different policy checks | Decide the intended role matrix and original-question editing behavior. Add positive and negative policy tests before exposing actions |
| Before persistent web sign-in and file preview | Token-only login/logout flow, default CORS and host-dependent file links | Test the chosen web session model, cross-origin headers if needed, expired link refresh and signed PDF/image fetch from real devices |
| Before video and async release | Queue workers, scheduler, LiveKit, Python agent and external services are independent dependencies | Verify one recorded and one unrecorded consultation, consent withdrawal, unavailable agent, delayed processing, retry and streaming through the actual proxy |

**Avoid promising unsupported screens.** No patient payment/checkout endpoint, reviews submission, push device registration, cross-doctor private file sharing, password reset, or real-time message subscription appears in v1. If a product requirement depends on one, schedule its API first. Avoid inferring these capabilities from a model or README reference.

## Delivery sequence

| Order | Deliverable | Definition of done |
|---|---|---|
| 1 | Shared examples and navigation | Both clients parse the same fixtures, handle expired credentials, registration, restore, pending and rejected roles, and clear state on account switch |
| 2 | Flutter patient → Vue doctor → Flutter patient | Book an available slot, recover from 422, start within the window, save a hidden draft, complete, publish and open the notice. No video dependency |
| 3 | Equivalent flows on the other devices | Vue patient and Flutter doctor can execute the same journey. Verify reschedule, cancellation, availability, presence and timezone boundaries |
| 4 | Patient records and prescribing | Doctor issues, reviews and voids a linked prescription. Patient reads PDF, records vitals and uploads a report. Verify ownership failures, expiry and analysis retry |
| 5 | Inbox, symptom search and assistant | Direct chat, question claim, anonymous display, read counts, emergency flags, streamed interruption and recovery work under rate limits |
| 6 | Video and transcript | Two devices join, decline or withdraw consent, reconnect, close, review and publish. Confirm patient access restrictions |
| Parallel web track after step 1 | Vue administration | Approve a doctor before onboarding real providers. Verify rejection and suspension, hospital visibility, audit entries and failed-work retries with metadata-only views |

### Using the examples

Load [fixtures.json](fixtures.json) as test data in both projects. Each named case contains actor, method, path, body, status and response. Prepend apiPrefix. The two groups have independent test data. IDs are only meaningful within their own group. Tokens have been replaced with placeholders. Dates are fixed for deterministic tests. For live requests select a fresh slot.

| Cases | Assertions to reuse |
|---|---|
| bookingFlow.newUser → registration → patientMe | Sign-in waits for registration proof, then hydrates data. Patient user ID 2 differs from patient profile ID 1 |
| bookingFlow.available → book → visitDetail | 09:00 clinic time becomes 03:00 UTC. Two timestamp encodings represent the same instant. in_person and in-person normalize to the same format |
| bookingFlow.slotConflict and tooEarly | 422 binds to the appointment field, 409 reloads the current visit. Neither error logs the user out |
| bookingFlow.draft → hidden → finish → publish → published → inbox | The patient sees null before publication and a 20-minute visit with the shared note afterwards. The notification target matches the appointment ID |
| alternateAuth.existingUser, pendingDoctor, pendingBlocked and restoreOffer | Pending verification goes to review. A deleted account never enters the app just because isNewUser is false |

### Local integration checklist

1. Use a disposable database, a valid app key and the locked Composer dependencies. Configure APP_URL for the device, CLINIC_TIMEZONE, database cache and queue. Set OTP_DEMO_MODE=true only in the isolated demo. Run `php artisan migrate --seed` on a fresh database and `php artisan storage:link` for avatars. Use a supported PHP installation with the desired database driver.
2. [DatabaseSeeder](../../database/seeders/DatabaseSeeder.php) supplies patient `01811000001` and doctor `01711000001`. Use the demo code returned by send-otp. Create a separate synthetic admin via `php artisan admin:make 01911000001 "Demo Admin"`. Register a new doctor to test pending review. The seeded visit already has a prescription, so book a fresh visit for issuing tests.
3. Run the API, `php artisan queue:work --tries=1 --timeout=600` and `php artisan schedule:work` separately. Keep the queue retry interval above the worker timeout. For calls see [local server setup](../../README.md#running-video-consultations-locally) and [transcriber instructions](../../tools/transcriber/README.md). The demo:video-call command provides an immediately startable visit. Clients only need API configuration and the room credentials returned at join.
4. For regular checks use `php artisan route:list --path=api/v1 --json` and `OTP_DEMO_MODE=true php artisan test` against isolated test settings. Test real concurrency separately on a disposable MySQL database ending in `_test`. [BookingRaceTest](../../tests/Feature/BookingRaceTest.php) empties that database.
5. Use the existing [appointment](../../tests/Feature/AppointmentRulesTest.php), [summary](../../tests/Feature/ConsultationSummaryTest.php), [prescription](../../tests/Feature/PrescriptionSafetyTest.php), [privacy](../../tests/Feature/ConversationAccessTest.php) and [stream](../../tests/Feature/ConsultationChatTest.php) cases when adding client integration tests.

**Verification scope.** The route guide matched all 108 Laravel routes by method and path. In a disposable copy with the locked dependencies and SQLite, 575 tests passed, 3 MySQL concurrency tests were skipped and none failed with demo OTP enabled. Without that setting, five account-deletion tests returned 503 during code delivery. Separate synthetic HTTP checks produced the example responses and confirmed the suspended-doctor issue. Live SMS, external providers, real calls, device networking and browser deployment remain unverified.
