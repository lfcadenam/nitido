<?php

namespace App\Http\Controllers\Api\v1;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\LoyaltyCard;
use App\Models\Service;
use App\Services\BookingAvailabilityService;
use App\Services\LoyaltyService;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AppointmentBookingController extends Controller
{
    public function __construct(
        protected BookingAvailabilityService $availabilityService,
        protected WhatsAppNotificationService $whatsAppService,
        protected LoyaltyService $loyaltyService
    ) {}

    /**
     * Look up client by phone to prefill details for returning clients.
     */
    public function lookupClient(Request $request): JsonResponse
    {
        $phone = preg_replace('/[^0-9]/', '', (string) $request->query('phone', ''));

        if (strlen($phone) < 7) {
            return response()->json([
                'success' => false,
                'data' => null,
            ]);
        }

        $cleanPhone10 = preg_replace('/^57(\d{10})$/', '$1', $phone);

        $customer = \App\Models\Customer::where('phone', 'LIKE', "%{$cleanPhone10}%")
            ->orWhere('phone', 'LIKE', "%{$phone}%")
            ->first();
        $appointment = null;

        if (! $customer) {
            $appointment = Appointment::where('client_phone', 'LIKE', "%{$cleanPhone10}%")
                ->orWhere('client_phone', 'LIKE', "%{$phone}%")
                ->orderBy('id', 'desc')
                ->first();
            if ($appointment) {
                try {
                    $customer = \App\Models\Customer::syncFromAppointment($appointment);
                } catch (\Throwable $e) {}
            }
        }

        if (! $customer && ! $appointment) {
            return response()->json([
                'success' => false,
                'data' => null,
            ]);
        }

        $name = $customer ? $customer->name : $appointment->client_name;
        $phoneVal = $customer ? $customer->phone : $appointment->client_phone;
        $email = $customer ? $customer->email : $appointment->client_email;
        $isRecurring = $customer ? $customer->isRecurring() : false;
        $isLegacy = $customer ? (bool) $customer->is_legacy : false;
        $isNew = $customer ? $customer->isNew() : true;
        $registeredAt = $customer && $customer->registered_at ? $customer->registered_at->toIso8601String() : null;

        $loyaltyData = null;
        if ($customer && Schema::hasTable('loyalty_cards')) {
            $card = LoyaltyCard::withoutGlobalScopes()
                ->where('tenant_id', $customer->tenant_id)
                ->where('customer_id', $customer->id)
                ->first();

            $stampsPerReward = $this->loyaltyService->getStampsPerReward($customer->tenant_id);
            $stampsCount = $card ? (int) $card->stamps_count : 0;
            $loyaltyData = [
                'stamps_count' => $stampsCount,
                'stamps_per_reward' => $stampsPerReward,
                'stamps_remaining' => max(0, $stampsPerReward - $stampsCount),
                'available_rewards' => $card ? (int) $card->available_rewards : 0,
                'total_stamps_earned' => $card ? (int) $card->total_stamps_earned : 0,
                'total_rewards_redeemed' => $card ? (int) $card->total_rewards_redeemed : 0,
                'card_token' => $card?->card_token,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'name' => $name,
                'phone' => $phoneVal,
                'email' => $email,
                'is_registered' => $isRecurring,
                'is_recurring' => $isRecurring,
                'is_legacy' => $isLegacy,
                'is_new' => $isNew,
                'registered_at' => $registeredAt,
                'loyalty' => $loyaltyData,
            ],
        ]);
    }

    /**
     * Hold / Lock a slot temporarily (15 minutes) while client finishes checkout.
     */
    public function hold(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service_id' => 'required|integer|exists:services,id',
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'start_time' => 'required|date_format:H:i',
            'client_name' => 'required|string|max:255',
            'client_phone' => 'required|string|max:20',
            'client_email' => 'nullable|email|max:255',
        ]);

        $service = Service::findOrFail($validated['service_id']);
        $date = Carbon::parse($validated['date']);
        $startTime = $validated['start_time'];

        if ($date->isToday()) {
            $slotDateTime = Carbon::parse($date->toDateString() . ' ' . $startTime);
            if ($slotDateTime->isPast()) {
                return response()->json([
                    'success' => false,
                    'message' => 'El horario seleccionado ya no se encuentra disponible por haber transcurrido.',
                ], 422);
            }
        }

        $txResult = DB::transaction(function () use ($service, $date, $startTime, $validated) {
            // Lock and verify slot is available
            $isAvailable = $this->availabilityService->isSlotAvailable($service, $date, $startTime);

            if (! $isAvailable) {
                return response()->json([
                    'success' => false,
                    'message' => 'El horario seleccionado ya no se encuentra disponible. Por favor elige otro horario.',
                ], 422);
            }

            $endTime = Carbon::parse($date->toDateString() . ' ' . $startTime)
                ->addMinutes($service->duration_minutes)
                ->format('H:i:s');

            if (Appointment::hasConflict($date, $startTime, $endTime, lockForUpdate: true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'El horario seleccionado ya se encuentra ocupado por otra cita. Por favor elige otro horario.',
                ], 422);
            }

            $appointment = new Appointment([
                'service_id' => $service->id,
                'client_name' => $validated['client_name'],
                'client_phone' => $validated['client_phone'],
                'client_email' => $validated['client_email'] ?? null,
                'appointment_date' => $date->toDateString(),
                'start_time' => $startTime . ':00',
                'end_time' => $endTime,
                'total_amount' => $service->base_price,
                'deposit_amount' => $service->deposit_amount,
                'deposit_paid' => 0,
                'balance_due' => $service->base_price,
                'payment_method' => PaymentMethod::NEQUI_TRANSFER,
                'status' => AppointmentStatus::PENDING_DEPOSIT,
            ]);
            $appointment->skipObserverAdminWhatsApp = true;
            $appointment->skipObserverClientWhatsApp = true;
            $appointment->save();

            return $appointment;
        });

        if ($txResult instanceof JsonResponse) {
            return $txResult;
        }

        /** @var Appointment $appointment */
        $appointment = $txResult;

        return response()->json([
            'success' => true,
            'message' => 'Cupo apartado temporalmente por 15 minutos.',
            'data' => [
                'appointment_id' => $appointment->id,
                'appointment_number' => $appointment->appointment_number,
                'expires_at' => $appointment->created_at->addMinutes(15)->toIso8601String(),
                'service' => [
                    'name' => $service->name,
                    'duration_minutes' => $service->duration_minutes,
                    'total_amount' => (float) $appointment->total_amount,
                    'deposit_amount' => (float) $appointment->deposit_amount,
                ],
                'date' => $appointment->appointment_date->toDateString(),
                'booking_date' => $appointment->appointment_date->toDateString(),
                'start_time' => substr($appointment->start_time, 0, 5),
                'end_time' => substr($appointment->end_time, 0, 5),
            ],
        ], 201);
    }

    /**
     * Confirm booking with Nequi receipt upload or gateway selection.
     */
    public function book(Request $request): JsonResponse
    {
        // Normalize payload parameters for maximum client compatibility
        $inputs = $request->all();
        if (isset($inputs['booking_date']) && ! isset($inputs['date'])) {
            $inputs['date'] = $inputs['booking_date'];
        }
        if (isset($inputs['start_time']) && is_string($inputs['start_time']) && trim($inputs['start_time']) !== '') {
            $inputs['start_time'] = substr(trim($inputs['start_time']), 0, 5);
        } else {
            $inputs['start_time'] = null;
        }
        if (isset($inputs['payment_method'])) {
            if ($inputs['payment_method'] === 'NEQUI') {
                $inputs['payment_method'] = 'NEQUI_TRANSFER';
            } elseif ($inputs['payment_method'] === 'BOLD') {
                $inputs['payment_method'] = 'BOLD_ONLINE';
            } elseif ($inputs['payment_method'] === 'CASH' || $inputs['payment_method'] === 'CASH_AT_LOCATION') {
                $inputs['payment_method'] = 'CASH_AT_LOCATION';
            }
        }
        $request->merge($inputs);

        if ($request->input('payment_method') === 'CASH') {
            $request->merge(['payment_method' => 'CASH_AT_LOCATION']);
        }

        $validated = $request->validate([
            'appointment_id' => 'nullable|integer|exists:appointments,id',
            'service_id' => 'required_without:appointment_id|integer|exists:services,id',
            'date' => 'required_without:appointment_id|date_format:Y-m-d|after_or_equal:today',
            'start_time' => 'nullable|date_format:H:i',
            'client_name' => 'required|string|max:255',
            'client_phone' => 'required|string|max:20',
            'client_email' => 'nullable|email|max:255',
            'client_notes' => 'nullable|string|max:1000',
            'payment_method' => ['required', Rule::in(['NEQUI_TRANSFER', 'BOLD_ONLINE', 'CASH_AT_LOCATION', 'CASH'])],
            'receipt' => 'nullable|file|mimes:jpeg,png,jpg,gif,svg,webp,pdf|max:10240', // Max 10MB
            'use_loyalty_reward' => 'nullable|boolean',
        ]);

        $useLoyaltyReward = $request->boolean('use_loyalty_reward');

        $tenant = app()->has('active_tenant') ? app('active_tenant') : \App\Models\Tenant::where('is_active', true)->first();
        if (! $useLoyaltyReward && $validated['payment_method'] === 'BOLD_ONLINE' && (! $tenant || ! $tenant->isBoldConfigured())) {
            return response()->json([
                'success' => false,
                'message' => 'El método de pago en línea (Bold) no está disponible temporalmente.',
            ], 422);
        }

        try {
            $txResult = DB::transaction(function () use ($request, $validated, $tenant, $useLoyaltyReward) {
                $appointment = null;
                $service = null;

                if (! empty($validated['appointment_id'])) {
                    $appointment = Appointment::lockForUpdate()->find($validated['appointment_id']);
                    if ($appointment) {
                        $service = $appointment->service ?: Service::find($appointment->service_id);
                    }
                }

                $wasNew = ! $appointment;

                if (! $appointment) {
                    $service = Service::findOrFail($validated['service_id']);
                    $date = Carbon::parse($validated['date']);
                    $hasExplicitTime = ! empty($validated['start_time']);

                    if ($date->isToday() && Carbon::now()->hour >= 17) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Las reservas con recogida para el mismo día solo están disponibles hasta las 5:00 PM. Por favor selecciona una fecha a partir de mañana.',
                        ], 422);
                    }

                    if ($hasExplicitTime) {
                        $startTime = $validated['start_time'];
                        $isAvailable = $this->availabilityService->isSlotAvailable($service, $date, $startTime);
                        if (! $isAvailable) {
                            return response()->json([
                                'success' => false,
                                'message' => 'El horario seleccionado ya no está disponible.',
                            ], 422);
                        }

                        $endTime = Carbon::parse($date->toDateString() . ' ' . $startTime)
                            ->addMinutes($service->duration_minutes)
                            ->format('H:i:s');

                        if (Appointment::hasConflict($date, $startTime, $endTime, lockForUpdate: true)) {
                            return response()->json([
                                'success' => false,
                                'message' => 'El horario seleccionado ya superó los cupos disponibles.',
                            ], 422);
                        }
                    } else {
                        // Modo NÍTIDO (solo fecha, horario pactado por WhatsApp): validar día laboral + cupo diario
                        $dateCheck = $this->availabilityService->getDateAvailability($service, $date);
                        if (! $dateCheck['is_available']) {
                            return response()->json([
                                'success' => false,
                                'message' => $dateCheck['is_open']
                                    ? 'Los cupos para esta fecha ya se encuentran agotados. Por favor elige otro día.'
                                    : 'La fecha seleccionada no está habilitada para atención. Por favor elige otro día.',
                            ], 422);
                        }

                        $maxDaily = $tenant ? $tenant->getMaxDailyCapacity() : null;
                        if ($maxDaily !== null) {
                            $usedDaily = Appointment::countActiveForDate($date, lockForUpdate: true);
                            if ($usedDaily >= $maxDaily) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'Los cupos para esta fecha acaban de completarse. Por favor elige otro día.',
                                ], 422);
                            }
                        }

                        $schedule = \App\Models\WorkingSchedule::where('day_of_week', $date->dayOfWeek)->first();
                        $scheduleOpen = $schedule ? substr($schedule->open_time, 0, 5) : '17:00';
                        // Recogida estándar de cascos NÍTIDO a partir de las 5:00 PM (17:00)
                        $startTime = $scheduleOpen >= '17:00' ? $scheduleOpen : '17:00';
                        $endTime = Carbon::parse($date->toDateString() . ' ' . $startTime)
                            ->addMinutes($service->duration_minutes)
                            ->format('H:i:s');
                    }

                    $appointment = new Appointment([
                        'service_id' => $service->id,
                        'client_name' => $validated['client_name'],
                        'client_phone' => $validated['client_phone'],
                        'client_email' => $validated['client_email'] ?? null,
                        'appointment_date' => $date->toDateString(),
                        'start_time' => $startTime . ':00',
                        'end_time' => $endTime,
                        'total_amount' => $service->base_price,
                        'deposit_amount' => $service->deposit_amount,
                        'deposit_paid' => 0,
                        'balance_due' => $service->base_price,
                    ]);
                } else {
                    if (Appointment::hasConflict($appointment->appointment_date, $appointment->start_time, $appointment->end_time, $appointment->id, lockForUpdate: true)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'La fecha u horario seleccionado ya no cuenta con cupos disponibles.',
                        ], 422);
                    }
                }

                $appointment->client_name = $validated['client_name'];
                $appointment->client_phone = $validated['client_phone'];
                $appointment->client_email = $validated['client_email'] ?? $appointment->client_email;
                $appointment->client_notes = $validated['client_notes'] ?? $appointment->client_notes;
                $appointment->payment_method = PaymentMethod::from($validated['payment_method']);

                if ($useLoyaltyReward) {
                    $serviceStamps = (int) ($service?->loyalty_stamps ?? 1);
                    if ($serviceStamps !== 1) {
                        return response()->json([
                            'success' => false,
                            'message' => 'El lavado gratis de tu Tarjeta de Sellos aplica únicamente para servicios individuales de 1 casco.',
                        ], 422);
                    }

                    $appointment->is_loyalty_reward = true;
                    $appointment->total_amount = 0;
                    $appointment->deposit_amount = 0;
                    $appointment->deposit_paid = 0;
                    $appointment->balance_due = 0;
                    $appointment->payment_method = PaymentMethod::CASH_AT_LOCATION;
                    $appointment->status = AppointmentStatus::CONFIRMED;
                } else {
                    // Si el centro no exige abono obligatorio, es pago al recoger o el abono del servicio es 0
                    $tenantRequiresDeposit = $tenant ? $tenant->requiresDeposit() : false;
                    $isZeroDeposit = (! $tenantRequiresDeposit)
                        || ((float) $appointment->deposit_amount <= 0)
                        || ((float) ($appointment->service?->deposit_amount ?? 0) <= 0);
                    if ($validated['payment_method'] === 'CASH_AT_LOCATION' || $isZeroDeposit) {
                        $appointment->deposit_amount = 0;
                        $appointment->deposit_paid = 0;
                        $appointment->balance_due = $appointment->total_amount;
                        $appointment->payment_method = PaymentMethod::CASH_AT_LOCATION;
                        $appointment->status = AppointmentStatus::CONFIRMED;
                    } elseif ($request->hasFile('receipt')) {
                        $path = $request->file('receipt')->store('receipts', 'public');
                        $appointment->deposit_proof_image = $path;
                        $appointment->status = AppointmentStatus::PENDING_VERIFICATION;
                    } elseif ($validated['payment_method'] === 'NEQUI_TRANSFER') {
                        $appointment->status = AppointmentStatus::PENDING_VERIFICATION;
                    } else {
                        $appointment->status = AppointmentStatus::PENDING_DEPOSIT;
                    }
                }

                // Diferir notificaciones de WhatsApp para dispararlas solo tras el COMMIT confirmado
                $appointment->skipObserverClientWhatsApp = true;
                $appointment->skipObserverAdminWhatsApp = true;
                $appointment->save();

                if ($useLoyaltyReward) {
                    $customer = \App\Models\Customer::syncFromAppointment($appointment);
                    if (! $customer) {
                        throw new \DomainException('No se encontró una tarjeta de sellos asociada a este número de celular.');
                    }
                    if ($appointment->customer_id !== $customer->id) {
                        $appointment->updateQuietly(['customer_id' => $customer->id]);
                    }
                    $this->loyaltyService->redeemRewardForAppointment($customer, $appointment);
                }

                return [
                    'appointment' => $appointment,
                    'was_new' => $wasNew,
                ];
            });
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        if ($txResult instanceof JsonResponse) {
            return $txResult;
        }

        /** @var Appointment $appointment */
        $appointment = $txResult['appointment'];
        $appointment->loadMissing('service');

        // Disparar notificaciones de WhatsApp únicamente después de confirmar el COMMIT en BD
        try {
            $this->whatsAppService->sendAdminNewBookingAlert($appointment);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("No se pudo enviar alerta de WhatsApp al administrador al agendar cita #{$appointment->appointment_number}: " . $e->getMessage());
        }

        try {
            $this->whatsAppService->sendBookingConfirmation($appointment);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("No se pudo enviar notificación de WhatsApp al cliente al agendar cita #{$appointment->appointment_number}: " . $e->getMessage());
        }

        $businessName = $tenant?->name ?: 'NÍTIDO';

        $confirmationMessage = $appointment->is_loyalty_reward
            ? "¡Tu lavado gratis en {$businessName} ha sido confirmado! Canjeaste 1 premio de tu Tarjeta de Sellos (\$0 COP)."
            : ($appointment->status === AppointmentStatus::CONFIRMED
                ? "¡Tu cupo en {$businessName} ha sido confirmado! Pagarás el valor total al recoger tu casco."
                : ($appointment->status === AppointmentStatus::PENDING_VERIFICATION
                    ? "¡Tu cupo en {$businessName} fue apartado! Validaremos tu comprobante y te confirmaremos por WhatsApp en breve."
                    : 'Reserva registrada. Procede con el pago en línea.'));

        return response()->json([
            'success' => true,
            'message' => $confirmationMessage,
            'data' => [
                'appointment_number' => $appointment->appointment_number,
                'status' => $appointment->status->value,
                'status_label' => $appointment->status->label(),
                'client_name' => $appointment->client_name,
                'service_name' => $appointment->service->name,
                'date' => $appointment->appointment_date->toDateString(),
                'booking_date' => $appointment->appointment_date->toDateString(),
                'start_time' => substr($appointment->start_time, 0, 5),
                'end_time' => substr($appointment->end_time, 0, 5),
                'total_amount' => (float) $appointment->total_amount,
                'deposit_amount' => (float) $appointment->deposit_amount,
                'balance_due' => (float) $appointment->balance_due,
                'is_loyalty_reward' => (bool) $appointment->is_loyalty_reward,
                'receipt_url' => $appointment->deposit_proof_image ? asset('storage/' . $appointment->deposit_proof_image) : null,
            ],
        ], 200);
    }

    /**
     * Check appointment status by appointment number, ID, or client phone.
     */
    public function status(string $appointmentNumber): JsonResponse
    {
        $cleanSearch = trim($appointmentNumber);
        $cleanPhone = preg_replace('/\D/', '', $cleanSearch);

        $query = Appointment::with(['service', 'tenant']);

        if (strlen($cleanPhone) >= 7) {
            $query->where(function ($q) use ($cleanSearch, $cleanPhone) {
                $q->where('appointment_number', $cleanSearch)
                  ->orWhere('id', $cleanSearch)
                  ->orWhere('client_phone', 'LIKE', "%{$cleanPhone}%");
            });
        } else {
            $query->where(function ($q) use ($cleanSearch) {
                $q->where('appointment_number', $cleanSearch)
                  ->orWhere('id', $cleanSearch);
            });
        }

        $appointments = $query->orderBy('appointment_date', 'desc')
            ->orderBy('start_time', 'desc')
            ->limit(3)
            ->get();

        if ($appointments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No encontramos ninguna cita con el código o número de celular ingresado.',
            ], 404);
        }

        $items = $appointments->map(function ($apt) {
            $rawPhone = preg_replace('/\D/', '', (string) $apt->client_phone);
            $maskedPhone = strlen($rawPhone) >= 7
                ? substr($rawPhone, 0, 3) . ' **** ' . substr($rawPhone, -3)
                : '*** ****';

            $nameParts = explode(' ', trim((string) $apt->client_name));
            $maskedName = count($nameParts) > 1
                ? $nameParts[0] . ' ' . mb_substr($nameParts[1], 0, 1) . '.'
                : $nameParts[0];

            return [
                'appointment_number' => $apt->appointment_number,
                'confirmation_token' => $apt->generateSecurityToken(),
                'status' => $apt->status->value,
                'status_label' => $apt->status->label(),
                'service_name' => $apt->service->name,
                'service' => [
                    'name' => $apt->service->name,
                    'duration_minutes' => $apt->service->duration_minutes,
                ],
                'client_name' => $maskedName,
                'client_phone' => $maskedPhone,
                'date' => $apt->appointment_date->toDateString(),
                'booking_date' => $apt->appointment_date->toDateString(),
                'start_time' => substr($apt->start_time, 0, 5),
                'end_time' => substr($apt->end_time, 0, 5),
                'total_amount' => (float) $apt->total_amount,
                'deposit_amount' => (float) $apt->deposit_amount,
                'deposit_paid' => (float) $apt->deposit_paid,
                'balance_due' => (float) $apt->balance_due,
                'verified_at' => $apt->verified_at?->toIso8601String(),
                'attendance_confirmed_at' => $apt->attendance_confirmed_at?->toIso8601String(),
                'can_self_cancel' => $apt->canBeCancelledByClient(),
                'cancellation_reason' => $apt->cancellation_reason,
                'cancelled_at' => $apt->cancelled_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'count' => count($items),
            'data' => $items[0],
            'appointments' => $items,
        ]);
    }

    /**
     * Confirm attendance for an appointment via API with security token verification.
     */
    public function confirmAttendanceApi(Request $request, string $appointmentNumber): JsonResponse
    {
        $appointment = Appointment::where('appointment_number', trim($appointmentNumber))->first();

        if (! $appointment) {
            return response()->json([
                'success' => false,
                'message' => 'Cita no encontrada.',
            ], 404);
        }

        $token = $request->input('token') ?? $request->header('X-Confirmation-Token');
        $phone = $request->input('phone');
        $apiKey = $request->header('X-API-Key');

        $isAuthorized = (auth()->check())
            || $appointment->validateSecurityToken($token, $phone)
            || ($apiKey && $apiKey === config('app.integrations_api_key'));

        if (! $isAuthorized) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para confirmar esta cita. Se requiere un token de confirmación válido o verificación de identidad.',
            ], 403);
        }

        $appointment->confirmAttendance();

        return response()->json([
            'success' => true,
            'message' => '¡Asistencia confirmada exitosamente! Te esperamos el día de tu cita.',
            'data' => [
                'appointment_number' => $appointment->appointment_number,
                'attendance_confirmed_at' => $appointment->attendance_confirmed_at->toIso8601String(),
                'status' => $appointment->status->value,
                'status_label' => $appointment->status->label(),
            ],
        ]);
    }

    /**
     * Cancel appointment by client via API.
     * Reglas:
     * 1. Observación / motivo de cancelación obligatorio.
     * 2. Debe faltar más de 24 horas para el inicio de la cita.
     */
    public function cancelAppointmentApi(Request $request, string $appointmentNumber): JsonResponse
    {
        $appointment = Appointment::where('appointment_number', trim($appointmentNumber))->first();

        if (! $appointment) {
            return response()->json([
                'success' => false,
                'message' => 'Cita no encontrada.',
            ], 404);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'cancellation_reason' => 'required|string|min:5|max:500',
        ], [
            'cancellation_reason.required' => 'Debes ingresar el motivo de la cancelación.',
            'cancellation_reason.min' => 'El motivo debe tener al menos 5 caracteres.',
            'cancellation_reason.max' => 'El motivo no puede exceder 500 caracteres.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first('cancellation_reason'),
                'errors' => $validator->errors(),
            ], 422);
        }

        if (! $appointment->canBeCancelledByClient()) {
            return response()->json([
                'success' => false,
                'message' => 'No es posible autocancelar la cita. Por políticas del salón, si faltan menos de 24 horas para el inicio, la cancelación solo puede ser gestionada directamente por la administración.',
                'can_self_cancel' => false,
            ], 422);
        }

        $appointment->update([
            'status' => AppointmentStatus::CANCELLED,
            'cancellation_reason' => strip_tags(trim($request->input('cancellation_reason'))),
            'cancelled_at' => now(),
        ]);

        try {
            $this->whatsAppService->sendAppointmentCancelled($appointment, $appointment->cancellation_reason);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("No se pudo enviar WhatsApp de cancelación para cita #{$appointment->appointment_number}: " . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Tu cita ha sido cancelada exitosamente.',
            'data' => [
                'appointment_number' => $appointment->appointment_number,
                'status' => $appointment->status->value,
                'status_label' => $appointment->status->label(),
                'cancellation_reason' => $appointment->cancellation_reason,
                'cancelled_at' => $appointment->cancelled_at->toIso8601String(),
            ],
        ]);
    }

    /**
     * Reschedule appointment by client via API.
     */
    public function rescheduleAppointmentApi(Request $request, string $appointmentNumber): JsonResponse
    {
        $appointment = Appointment::with('service')
            ->where('appointment_number', trim($appointmentNumber))
            ->first();

        if (! $appointment) {
            return response()->json([
                'success' => false,
                'message' => 'Cita no encontrada.',
            ], 404);
        }

        if (! $appointment->canBeRescheduledByClient()) {
            return response()->json([
                'success' => false,
                'message' => 'No es posible reagendar la cita automáticamente. Por políticas del salón, si faltan menos de 24 horas para el inicio, la reprogramación debe ser gestionada directamente con la administración.',
            ], 422);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'new_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'new_time' => 'required|date_format:H:i',
            'reason' => 'nullable|string|max:500',
        ], [
            'new_date.required' => 'Debes ingresar la nueva fecha.',
            'new_date.after_or_equal' => 'La nueva fecha debe ser igual o posterior a hoy.',
            'new_time.required' => 'Debes ingresar el nuevo horario.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $service = $appointment->service;
        $newDate = Carbon::parse($request->input('new_date'));
        $newStartTime = $request->input('new_time');

        if ($newDate->isToday()) {
            $slotDateTime = Carbon::parse($newDate->toDateString() . ' ' . $newStartTime);
            if ($slotDateTime->isPast()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No es posible reagendar a un horario que ya pasó.',
                ], 422);
            }
        }

        $newEndTime = Carbon::parse($newDate->toDateString() . ' ' . $newStartTime)
            ->addMinutes($service->duration_minutes)
            ->format('H:i:s');

        // Verificar conflicto excluyendo la cita actual
        $conflict = Appointment::hasConflict(
            $newDate,
            $newStartTime,
            $newEndTime,
            excludeAppointmentId: $appointment->id,
            tenantId: $appointment->tenant_id
        );

        if ($conflict) {
            return response()->json([
                'success' => false,
                'message' => 'El horario seleccionado ya se encuentra ocupado por otra cita.',
            ], 422);
        }

        $oldDate = $appointment->appointment_date ? $appointment->appointment_date->toDateString() : '';
        $oldDateFormatted = $appointment->appointment_date ? $appointment->appointment_date->locale('es')->isoFormat('dddd D [de] MMMM') : '';
        $oldTime = Appointment::formatTime12h($appointment->start_time);

        $appointment->appointment_date = $newDate->toDateString();
        $appointment->start_time = strlen($newStartTime) === 5 ? $newStartTime . ':00' : $newStartTime;
        $appointment->end_time = $newEndTime;

        if ($appointment->status === AppointmentStatus::CANCELLED) {
            $appointment->status = $appointment->deposit_paid > 0
                ? AppointmentStatus::CONFIRMED
                : AppointmentStatus::PENDING_VERIFICATION;
        }

        $appointment->cancelled_at = null;
        $appointment->cancellation_reason = null;
        $appointment->attendance_confirmed_at = null;
        $appointment->reminder_24h_sent_at = null;
        $appointment->skipObserverRescheduleWhatsApp = true;
        $appointment->save();

        try {
            if ($oldDate && $oldDate !== $newDate->toDateString()) {
                $this->availabilityService->recalculateLunchForDate($oldDate, $appointment->tenant_id);
            }
            $this->availabilityService->adjustLunchForAppointment($appointment);
        } catch (\Throwable $e) {}

        try {
            $this->whatsAppService->sendAppointmentRescheduled($appointment, $oldDateFormatted, $oldTime);
        } catch (\Throwable $e) {}

        return response()->json([
            'success' => true,
            'message' => 'Tu cita ha sido reagendada exitosamente.',
            'data' => [
                'appointment_number' => $appointment->appointment_number,
                'status' => $appointment->status->value,
                'status_label' => $appointment->status->label(),
                'new_date' => $appointment->appointment_date->toDateString(),
                'new_start_time' => substr($appointment->start_time, 0, 5),
                'new_end_time' => substr($appointment->end_time, 0, 5),
                'voucher_url' => url("/reserva/confirmacion/{$appointment->appointment_number}"),
            ],
        ]);
    }
}