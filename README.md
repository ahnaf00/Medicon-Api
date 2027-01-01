<div align="center">

# MediCon API

**Telemedicine for Bangladesh, from appointment booking to doctor-reviewed follow-up.**

![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-565A91?logo=php&logoColor=white)
![Sanctum 4](https://img.shields.io/badge/Sanctum-4-006C65)
![LiveKit](https://img.shields.io/badge/Video-LiveKit-164E63)
![Pest 5](https://img.shields.io/badge/Pest-5-8B5CF6)
![Docker Compose](https://img.shields.io/badge/Docker-Compose-2496ED?logo=docker&logoColor=white)

[Flutter app](https://github.com/ahnaf00/Medicon-Frontend-Flutter) · [API reference](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docs/frontend/api.md) · [Run locally](#run-the-api-for-flutter) · [Architecture](#architecture) · [Tests](#testing)

</div>

---

Two patients in Dhaka select the same 9:00 AM appointment. MediCon checks the slot again inside the booking transaction. The first patient gets the visit. The second gets a conflict message and can pick another time.

The same Laravel API manages the video call, prescriptions and follow-up. Either participant can decline recording and still join. The doctor can write notes manually, and the patient sees the summary only after publication.

## The app in action

<table>
  <tr>
    <td width="25%"><img src="https://raw.githubusercontent.com/ahnaf00/Medicon-Frontend-Flutter/aea7e6da5a3684c69d88895fbb40a5a4df86b495/preview/patient.png" alt="Patient home with the next appointment and live consultation shortcut"></td>
    <td width="25%"><img src="https://raw.githubusercontent.com/ahnaf00/Medicon-Frontend-Flutter/aea7e6da5a3684c69d88895fbb40a5a4df86b495/preview/booking.png" alt="Doctor profile with available half-hour slots in Dhaka time"></td>
    <td width="25%"><img src="https://raw.githubusercontent.com/ahnaf00/Medicon-Frontend-Flutter/aea7e6da5a3684c69d88895fbb40a5a4df86b495/preview/consultation.png" alt="Scheduled video visit waiting for the doctor to start"></td>
    <td width="25%"><img src="https://raw.githubusercontent.com/ahnaf00/Medicon-Frontend-Flutter/aea7e6da5a3684c69d88895fbb40a5a4df86b495/preview/doctor.png" alt="Doctor dashboard with today's visits, availability and earnings"></td>
  </tr>
  <tr>
    <th>Patient home</th>
    <th>Booking</th>
    <th>Live consultation</th>
    <th>Doctor dashboard</th>
  </tr>
</table>

These screens come from the [Flutter client](https://github.com/ahnaf00/Medicon-Frontend-Flutter/tree/main/preview) and use synthetic data. This repository contains the API, database migrations, background jobs and Python recording agent.

| Who | What they can do |
| --- | --- |
| **Patients** | Browse doctors and hospitals, book or move visits, ask questions, track vitals, upload reports and download prescriptions. |
| **Verified doctors** | Set weekly hours and exceptions, manage appointments, review transcripts, publish summaries and issue or replace prescriptions. |
| **Administrators** | Review doctor credentials, manage accounts and hospitals, inspect visit metadata, audit changes and retry failed jobs. |

## Engineering highlights

| Problem | How MediCon handles it |
| --- | --- |
| Two patients request the same slot | On MySQL, the [booking transaction](app/Http/Controllers/Api/AppointmentController.php) uses `READ COMMITTED`, locks the doctor's row and checks the slot again. A patient row lock also protects against overlapping visits with different doctors. |
| A specialist has no openings today | [Symptom search](app/Services/DoctorRankingService.php) looks ahead 14 days. The ranking gives 46% weight to the next free slot, 27% to completed visits and 27% to experience. Doctor ID breaks ties. |
| Someone withdraws recording consent | The [Python agent](tools/transcriber/README.md) stops recording when it observes the change. Laravel checks each uploaded audio interval against the consent history. |
| The recording agent disconnects | A delayed job can [finalize the transcript](app/Services/ConsultationTranscriptPipeline.php). A database lock prevents the job and the agent's completion request from starting the same transcription twice. |
| A patient opens a draft | The [summary endpoint](app/Http/Controllers/Api/ConsultationController.php) returns `summary: null` until the doctor publishes. The [transcript policy](app/Policies/AppointmentPolicy.php) also requires that the published summary use the transcript as its source. |
| A prescription needs correction | Doctors can void an issued prescription with a reason and link its replacement. A [medicine name match](app/Services/AllergyCheck.php) against a recorded allergy requires explicit acknowledgement. |

## Architecture

Laravel owns appointment state, authorization and publication. LiveKit carries the call media. An optional Python agent sends audio to Laravel for queued processing.

```mermaid
flowchart TB
    Client["Flutter app"] -->|REST and server-sent events| API["Laravel API · Sanctum"]
    Client <-->|Audio and video| Room["LiveKit room"]
    API -->|Room control and consent updates| Room
    API --> DB[("SQLite or MySQL")]
    API --> Files["Private file storage"]
    API --> Queue["Database queue"]
    Queue --> Worker["Laravel worker"]
    Worker --> DB
    Worker --> Files
    Worker -->|Reports and transcripts| Gemini["Gemini"]
    API -->|Symptom search and chat| Gemini
    Room -->|Consented audio| Agent["Python agent"]
    Agent -->|Audio chunks and completion| API
```

The [scheduler](routes/console.php) sends reminders, expires unattended appointments and recovers stalled transcript processing. The [worker](app/Jobs) handles longer tasks such as report analysis, transcription and summary drafting.

### One visit, two clocks

The [slot service](app/Services/DoctorSlotService.php) builds 30-minute openings from weekly hours, exceptions and existing visits. A 9:00 AM slot in `Asia/Dhaka` is stored as 03:00 UTC. Clients should send the exact `datetime` returned by the slots endpoint.

```mermaid
stateDiagram-v2
    [*] --> scheduled
    scheduled --> scheduled : Patient reschedules
    scheduled --> cancelled : Participant cancels
    scheduled --> no_show : Doctor marks absence
    scheduled --> expired : Start window closes
    scheduled --> in_progress : Doctor starts visit
    in_progress --> completed : Doctor ends visit or time limit reached
```

Patients can move or cancel a visit while **more than 60 minutes** remain. Doctors can start from **15 minutes before** the appointment through **two hours after** it. The [same rules](app/Services/AppointmentLifecycle.php) govern video and in-person visits.

## Run the API for Flutter

> [!IMPORTANT]
> This is a local development demo. Use synthetic data. The [phone service](app/Services/PhoneOtpService.php) uses a fixed code and has no SMS provider. Keep the demo private.

### Quick start with Docker Compose

The [Compose setup](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/compose.yaml), video visit filter and API reference live on the [`flutter-frontend` branch](https://github.com/ahnaf00/Medicon-Api/tree/flutter-frontend). For a fresh checkout, run the commands below with port 8000 free. To run directly from `main`, use the PHP and SQLite instructions below.

```sh
git clone --branch flutter-frontend https://github.com/ahnaf00/Medicon-Api.git
cd Medicon-Api
docker compose up -d --build
docker compose logs -f api
```

Once Laravel starts, press Ctrl+C to leave the log view. The container keeps running.

```sh
curl -fsS http://127.0.0.1:8000/up
curl -fsS http://127.0.0.1:8000/api/v1/doctors
```

The [startup script](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docker/start.sh) creates the application key, migrates SQLite and seeds a fresh database. It also runs the API, queue worker and scheduler. `docker compose down` stops the service and preserves the named volume with the database, key and uploads. Rebuild after source changes.

| Demo account | Mobile number | What to try |
| --- | --- | --- |
| Patient | `01811000001` | Open **Home → Live consultation** or view the seeded prescription. |
| Doctor | `01711000001` | Open **My practice** and check the weekly schedule. |
| Administrator | `01911000001` | Review doctors, visits and system health. |

Request a code first, then enter **`123456`**. The admin account is created by the Docker startup script or the manual setup below.

<details>
<summary><strong>Run Laravel directly with PHP and SQLite</strong></summary>

Use PHP 8.5, Composer 2, PDO SQLite, Mbstring and XML support. Start in a fresh checkout. The example environment defaults to MySQL.

```sh
composer install
cp .env.example .env
touch database/database.sqlite
```

Set these values in `.env` before migrating.

```dotenv
APP_URL=http://127.0.0.1:8000
APP_DEBUG=false
DB_CONNECTION=sqlite
DB_DATABASE=database/database.sqlite
CLINIC_TIMEZONE=Asia/Dhaka
OTP_DEMO_MODE=true
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=900
```

```sh
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan admin:make 01911000001 "Demo Admin"
php artisan serve --host=127.0.0.1 --port=8000
```

Run `php artisan queue:work --tries=1 --timeout=600` and `php artisan schedule:work` in separate terminals. On later starts, use `php artisan migrate` without reseeding.

</details>

### Connect the Flutter client

In a separate directory, clone the [mobile project](https://github.com/ahnaf00/Medicon-Frontend-Flutter). With Flutter installed, run the phone-sized preview in Chrome.

```sh
git clone https://github.com/ahnaf00/Medicon-Frontend-Flutter.git
cd Medicon-Frontend-Flutter
flutter pub get
flutter run -d chrome --no-web-resources-cdn
```

| Client | API base URL | Local networking |
| --- | --- | --- |
| Chrome on the host | `http://127.0.0.1:8000/api/v1` | Default for the Flutter web preview |
| Android emulator | `http://10.0.2.2:8000/api/v1` | Default for the mobile app and the Compose host URL |
| Android phone over USB | `http://127.0.0.1:8000/api/v1` | Run `adb reverse tcp:8000 tcp:8000` first |

For a USB phone, use `flutter run --dart-define=API_URL=http://127.0.0.1:8000/api/v1`. Set Laravel's `APP_URL` to the same origin **without** `/api/v1` so generated file links resolve on that device. For Compose, change the value in `compose.yaml` and recreate the service with `docker compose up -d`.

## Try the API

The [v1 reference](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docs/frontend/api.md) covers **106 client operations** and **2 internal transcriber operations**. Protected routes accept a Sanctum bearer token. This example uses Bash, curl and jq to sign in as the demo patient, list their upcoming visits and revoke the token.

```bash
api=http://127.0.0.1:8000/api/v1

curl -fsS "$api/auth/send-otp" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"phone":"01811000001"}'

token=$(curl -fsS "$api/auth/verify-otp" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"phone":"01811000001","otp":"123456"}' | jq -er '.access_token')

curl -fsS "$api/appointments?when=upcoming" \
  -H 'Accept: application/json' -H "Authorization: Bearer $token" \
  | jq '.data[] | {id, datetime, format, status}'

curl -fsS -X POST "$api/auth/logout" \
  -H 'Accept: application/json' -H "Authorization: Bearer $token"
unset token
```

### From booking to follow-up

All paths below are relative to `/api/v1`. The [request and response examples](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docs/frontend/fixtures.json) include a successful booking, a slot conflict and a summary before and after publication.

| Step | Endpoint | What matters |
| --- | --- | --- |
| Find an opening | `GET /doctors/{id}/slots?date=YYYY-MM-DD` | The date is a clinic calendar day. Only offer available future slots. |
| Book | `POST /appointments` | Send `doctor_user_id`, `appointment_datetime` and `format` (`video` or `in_person`). Refresh availability if the slot is taken. |
| Choose recording consent | `POST /appointments/{id}/call/consent` | Each participant sends their own boolean choice before joining and can change it later. |
| Join a call | `POST /appointments/{id}/call/token` | The doctor's first token starts the visit. An early patient request returns `409`. |
| End the call | `POST /appointments/{id}/call/end` | The assigned doctor completes the visit and closes the room. |
| Share notes | `PUT /consultations/{id}/summary` | The doctor saves a draft, then sends the full note with `publish: true` after completion. |
| Ask a follow-up | `POST /ai/consultation-chat` | The patient receives server-sent events based on a completed visit with a published summary. |

## Running video consultations locally

The basic demo supports scheduling and manual notes without a media server. **Live calls require LiveKit.** Recording is optional. Transcription and draft generation also require the [Python agent](tools/transcriber/README.md), a queue worker and Gemini credentials.

<details>
<summary><strong>Set up a local video call and optional recording</strong></summary>

Use the direct PHP setup above for this walkthrough. Run Laravel and LiveKit on the same host. Use two separate browser profiles for the doctor and patient. For two phones, use a private test network and addresses reachable from each device.

1. Configure Laravel's `.env`. Generate separate random values of at least 32 characters for the two secrets. Keep all service keys off the client.

   | Variable | Local value |
   | --- | --- |
   | `LIVEKIT_URL` | `ws://127.0.0.1:7880` for host browsers, or the LiveKit host address reachable from each device |
   | `LIVEKIT_HTTP_URL` | `http://127.0.0.1:7880` for Laravel on the host |
   | `LIVEKIT_API_KEY` / `LIVEKIT_API_SECRET` | `devkey` and the same secret used by LiveKit |
   | `TRANSCRIBER_SECRET` | Separate shared secret for Laravel and the recording agent |
   | `GEMINI_API_KEY` | Server-side key for transcription, drafts and other model features |

2. For a host-only test, export `LIVEKIT_API_SECRET` in your shell with the same value as in Laravel. Start LiveKit in a separate terminal.

   ```sh
   docker run --rm -p 127.0.0.1:7880:7880 -p 127.0.0.1:7881:7881 \
     -p 127.0.0.1:7882:7882/udp livekit/livekit-server \
     --dev --bind 0.0.0.0 --node-ip 127.0.0.1 --keys "devkey: ${LIVEKIT_API_SECRET:?Set the LiveKit secret first}"
   ```

3. For recording, follow the [agent setup](tools/transcriber/README.md#setup-once). Set PHP's `upload_max_filesize` to at least `16M` and `post_max_size` to at least `20M`. Restart Laravel and its workers after configuration changes.
4. Run `php artisan demo:video-call` to create a visit starting now. Sign in separately as the seeded doctor and patient. The doctor opens **Visits** and joins first. The patient opens **Home → Live consultation → Join video visit**.
5. Each participant chooses whether to allow recording. With both participants' consent, the agent writes separate audio files for each speaker. After the call, the doctor reviews the draft and decides what to publish.

| Symptom | First check |
| --- | --- |
| Join is disabled | Confirm the doctor has started this video appointment. Booking alone leaves it scheduled. |
| Transcript stays open | Check the agent's completion request. The fallback runs after 180 seconds by default and needs a running worker. |
| Processing stalls or fails | Check the worker, Gemini credentials and Laravel logs. A failed transcript can be retried from the doctor's screen. |
| Agent receives `401` or `503` | Check that both services have the same valid `TRANSCRIBER_SECRET`. |
| Audio upload returns `413` or `422` | Check PHP request limits and the uploaded file. Rejected files can remain in the agent's local storage. |

</details>

## Testing

Run the PHP suite from a checkout with Composer dependencies installed and an application key configured.

```sh
OTP_DEMO_MODE=true DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact
php artisan route:list --path=api/v1
```

| SQLite test run | Passed | Assertions | MySQL-only tests skipped |
| --- | ---: | ---: | ---: |
| `main` | 575 | 2,165 | 3 |
| `flutter-frontend` | 576 | 2,171 | 3 |

| What to review | Executable examples |
| --- | --- |
| Booking windows, conflicts and pagination | [Appointment rules](tests/Feature/AppointmentRulesTest.php) · [Visit filters](tests/Feature/VisitListPagingTest.php) · [Concurrent requests](tests/Feature/BookingRaceTest.php) |
| Recording and patient access | [Call consent](tests/Feature/ConsultationCallTest.php) · [Transcripts](tests/Feature/ConsultationTranscriptTest.php) · [Summary publication](tests/Feature/ConsultationSummaryTest.php) |
| Records and prescriptions | [Private files](tests/Feature/MedicalRecordStorageTest.php) · [Prescription safety](tests/Feature/PrescriptionSafetyTest.php) · [PDF downloads](tests/Feature/PrescriptionDownloadTest.php) |

> [!WARNING]
> The [MySQL race tests](tests/Feature/BookingRaceTest.php) empty database tables. Use an isolated, disposable database whose name ends in `_test`. Never point them at a shared database.

## Scope and limitations

- **Clinical review.** The doctor controls publication. Symptom matching, report analysis and draft summaries require human review. The allergy check compares names and does not cover drug classes.
- **Deployment.** The Compose configuration is a local demo. Real deployment needs SMS delivery, HTTPS and WSS, and a review of account suspension, response fields and data retention. See the [backend review](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docs/frontend/README.md#backend-work-to-prioritize).
- **External services.** The PHP test results do not establish live media connectivity or provider availability. Verify calls, consent withdrawal and transcription with two clients before relying on them.

## Repository guide

| Path | Start here for |
| --- | --- |
| [routes/api.php](routes/api.php) | Versioned endpoints, throttling and role middleware |
| [app/Policies](app/Policies) | Participant, owner and publication checks |
| [app/Services](app/Services) | Scheduling, doctor ranking, prescriptions and consultation logic |
| [database](database) | Schema, factories and demo data |
| [docs/frontend](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docs/frontend/README.md) | API contracts, [screen workflows](https://github.com/ahnaf00/Medicon-Api/blob/flutter-frontend/docs/frontend/workflows.md) and fixtures |
| [tools/transcriber](tools/transcriber/README.md) | Recording, upload retries and agent tests |

---

[Ahnaf Anan](https://github.com/ahnaf00) · [MediCon API](https://github.com/ahnaf00/Medicon-Api) · [MediCon Mobile](https://github.com/ahnaf00/Medicon-Frontend-Flutter)
