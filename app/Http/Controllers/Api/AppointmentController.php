<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Appointments\StoreAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentLifecycle;
use App\Services\DoctorSlotService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AppointmentController extends Controller
{
    /** Statuses of a visit that is still ahead or running. */
    private const OPEN_STATUSES = ['scheduled', 'in_progress'];

    /**
     * The caller's visits, 20 per page (audit DB-003 / H3).
     * - `when=upcoming`: scheduled or in progress, soonest first.
     * - `when=past`: everything else, newest first.
     * - no `when`: all visits, newest first.
     * - `from` / `to` (ISO-8601 instants): only visits starting in [from, to), soonest first.
     * - `status`, `format`, `patient_user_id`: narrow further. Ownership scoping always applies.
     */
    public function index(Request $request):AnonymousResourceCollection
    {
        $request->validate([
            'when' => ['nullable', 'in:upcoming,past'],
            'format' => ['nullable', 'in:video,in_person'],
            'status' => ['nullable', 'in:scheduled,in_progress,completed,cancelled,no_show,expired'],
            'patient_user_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'after:from', 'required_with:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $appointments = $this->scopedToCaller(Appointment::query(), $request->user())
            ->with(['doctor.doctorProfile', 'patient.patientProfile'])
            ->when($request->when === 'upcoming', fn ($q) => $q->whereIn('status', self::OPEN_STATUSES))
            ->when($request->when === 'past', fn ($q) => $q->whereNotIn('status', self::OPEN_STATUSES))
            ->when($request->input('format'), fn ($q, $format) => $q->where('format', $format))
            ->when($request->status, fn ($q, $status) => $q->where('status', $status))
            ->when($request->patient_user_id, fn ($q, $id) => $q->where('patient_user_id', $id))
            ->when($request->from, fn ($q) => $q
                ->where('appointment_datetime', '>=', Carbon::parse($request->from)->utc())
                ->where('appointment_datetime', '<', Carbon::parse($request->to)->utc()));

        $soonestFirst = $request->when === 'upcoming' || $request->filled('from');
        $appointments->orderBy('appointment_datetime', $soonestFirst ? 'asc' : 'desc')
            ->orderBy('id', $soonestFirst ? 'asc' : 'desc');

        return AppointmentResource::collection($appointments->paginate($request->integer('per_page', 20)));
    }

    /** One visit, for either person in it (H3: screens no longer search the whole list). */
    public function show(Request $request, int $id): AppointmentResource
    {
        $appointment = Appointment::with(['doctor.doctorProfile', 'patient.patientProfile'])->findOrFail($id);

        Gate::authorize('view', $appointment);

        // The doctor sees a draft summary; the patient only a published one (audit G7).
        $appointment->loadExists((int) $appointment->doctor_user_id === (int) $request->user()->id
            ? 'consultationSummary'
            : ['consultationSummary' => fn ($q) => $q->whereNotNull('published_at')]);

        return new AppointmentResource($appointment);
    }

    /**
     * A doctor sees the visits they hold as the doctor; anyone else sees their own as the
     * patient. Also adds `has_summary` (a patient only counts a published summary, audit G7).
     */
    private function scopedToCaller(Builder $query, User $user): Builder
    {
        if ($user->hasRole('doctor')) {
            return $query->where('doctor_user_id', $user->id)->withExists('consultationSummary');
        }

        return $query->where('patient_user_id', $user->id)
            ->withExists(['consultationSummary' => fn ($q) => $q->whereNotNull('published_at')]);
    }

    public function store(StoreAppointmentRequest $request, DoctorSlotService $slots):JsonResponse
    {
        $validated = $request->validated();

        // An offset in the value wins; a bare "Y-m-d H:i:s" is clinic (Dhaka) time. Stored as UTC.
        $start = Carbon::parse($validated['appointment_datetime'], DoctorSlotService::timezone())->utc();

        if (! $start->isFuture()) {
            throw ValidationException::withMessages([
                'appointment_datetime' => 'Appointments must be scheduled for a future time.',
            ]);
        }

        $doctorId = (int) $validated['doctor_user_id'];

        // Lock the doctor's row so two patients can't take the same slot at once.
        $appointment = self::slotTransaction(function () use ($request, $validated, $doctorId, $start, $slots) {
            $doctor = User::verifiedDoctors()->whereKey($doctorId)->lockForUpdate()->first();

            if (! $doctor || ! $slots->isBookable($doctorId, $start)) {
                throw ValidationException::withMessages([
                    'appointment_datetime' => 'That time is not an available slot for this doctor.',
                ]);
            }

            $this->ensureNoOverlap($request->user()->id, $start);

            return Appointment::create([
                'patient_user_id'       => $request->user()->id,
                'doctor_user_id'        => $doctorId,
                'appointment_datetime'  => $start,
                'format'                => $validated['format'],
                'notes'                 => $validated['notes'] ?? null,
                'status'                => 'scheduled',
            ]);
        });

        return response()->json([
            'message'       => 'Appointment booked successfully.',
            'appointment'   => $appointment->load(['doctor', 'doctor.doctorProfile']),
        ], 201);
    }

    /**
     * Doctor moves a visit through its lifecycle. Starting stamps `started_at`;
     * completing stamps `ended_at` and writes `duration_minutes`.
     */
    public function updateStatus(Request $request, AppointmentLifecycle $lifecycle, $id):JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:in_progress,completed,no_show'],
        ]);

        $appointment = Appointment::findOrFail($id);

        Gate::authorize('updateStatus', $appointment);

        $to = $validated['status'];

        if (! $lifecycle->canTransition($appointment, $to)) {
            return response()->json([
                'message' => $lifecycle->rejectionMessage($appointment, $to),
            ], 409);
        }

        $lifecycle->transition($appointment, $to);

        return response()->json([
            'message' => 'Appointment status updated.',
            'appointment' => new AppointmentResource($appointment->load(['doctor.doctorProfile', 'patient.patientProfile'])),
        ]);
    }

    public function cancel(Request $request, $id):JsonResponse
    {
        $appointment = DB::transaction(function () use ($request, $id) {
            $appointment = Appointment::lockForUpdate()->findOrFail($id);

            Gate::authorize('cancel', $appointment);

            if ($appointment->status !== 'scheduled') {
                throw ValidationException::withMessages([
                    'status' => 'Only a scheduled appointment can be cancelled.',
                ]);
            }

            // The doctor may cancel any time; the patient only until the cut-off (audit F10).
            if ($request->user()->id === (int) $appointment->patient_user_id
                && ! AppointmentLifecycle::patientMayChange($appointment)) {
                throw ValidationException::withMessages(['status' => self::cutOffMessage()]);
            }

            $appointment->update(['status' => 'cancelled']);

            return $appointment;
        });

        return response()->json([
            'message' => 'Appointment cancelled successfully.',
            'appointment' => $appointment,
        ], 200);
    }

    /**
     * The patient moves a scheduled visit to another free slot with the same
     * doctor, until the cut-off. Same row, so its id and payment stay (audit F10).
     */
    public function reschedule(Request $request, DoctorSlotService $slots, $id):JsonResponse
    {
        $validated = $request->validate([
            'appointment_datetime' => ['required', 'date'],
        ]);

        $start = Carbon::parse($validated['appointment_datetime'], DoctorSlotService::timezone())->utc();

        $appointment = self::slotTransaction(function () use ($request, $slots, $id, $start) {
            $appointment = Appointment::lockForUpdate()->findOrFail($id);

            Gate::authorize('reschedule', $appointment);

            if ($appointment->status !== 'scheduled') {
                throw ValidationException::withMessages([
                    'status' => 'Only a scheduled appointment can be moved.',
                ]);
            }

            if (! AppointmentLifecycle::patientMayChange($appointment)) {
                throw ValidationException::withMessages(['status' => self::cutOffMessage()]);
            }

            if (! $start->isFuture() || $start->equalTo($appointment->appointment_datetime)) {
                throw ValidationException::withMessages([
                    'appointment_datetime' => 'Choose a different, future time.',
                ]);
            }

            // Same lock order as booking: the doctor's row first.
            User::whereKey($appointment->doctor_user_id)->lockForUpdate()->first();

            if (! $slots->isBookable((int) $appointment->doctor_user_id, $start)) {
                throw ValidationException::withMessages([
                    'appointment_datetime' => 'That time is not an available slot for this doctor.',
                ]);
            }

            $this->ensureNoOverlap((int) $appointment->patient_user_id, $start, $appointment->id);

            $appointment->update(['appointment_datetime' => $start]);

            return $appointment;
        });

        return response()->json([
            'message' => 'Appointment moved.',
            'appointment' => new AppointmentResource($appointment->load(['doctor.doctorProfile', 'patient.patientProfile'])),
        ]);
    }

    /**
     * A patient can't hold two visits at overlapping times, even with different
     * doctors (audit F10). Locks the patient's row so two bookings can't both pass.
     */
    private function ensureNoOverlap(int $patientId, Carbon $start, ?int $exceptId = null): void
    {
        User::whereKey($patientId)->lockForUpdate()->first();

        $length = DoctorSlotService::SLOT_DURATION;

        $clash = Appointment::where('patient_user_id', $patientId)
            ->whereIn('status', ['scheduled', 'in_progress'])
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->where('appointment_datetime', '>', $start->copy()->subMinutes($length))
            ->where('appointment_datetime', '<', $start->copy()->addMinutes($length))
            ->with('doctor:id,name')
            ->first();

        if ($clash) {
            $at = $clash->appointment_datetime->copy()->setTimezone(DoctorSlotService::timezone())->format('g:i A');
            throw ValidationException::withMessages([
                'appointment_datetime' => "You already have a visit with {$clash->doctor?->name} at {$at}. Choose another time.",
            ]);
        }
    }

    /**
     * A transaction for "lock, then check the slot is still free" (task B3).
     *
     * MySQL's default REPEATABLE READ fixes a snapshot at the transaction's
     * first plain read (here the role or cache lookup before the lock), so a
     * request that waited for the lock would still miss the visit the winner
     * just booked, and both would succeed. READ COMMITTED makes every read see
     * the latest committed rows. MySQL can't change it inside an open
     * transaction, so it is set only at the outer level.
     */
    private static function slotTransaction(\Closure $callback): mixed
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return DB::transaction($callback);
    }

    private static function cutOffMessage(): string
    {
        $minutes = AppointmentLifecycle::PATIENT_CHANGE_CUTOFF_MINUTES;

        return "A visit can be cancelled or moved only until {$minutes} minutes before it starts.";
    }
}
