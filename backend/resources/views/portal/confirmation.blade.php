@extends('portal.layout')

@php
    $salonName = $appointment->tenant?->short_name ?: ($appointment->tenant?->name ?: 'NÍTIDO');
    $hasDeposit = (float) $appointment->deposit_amount > 0;
@endphp

@section('title', 'Confirmación de Reserva #' . $appointment->appointment_number . ' | ' . $salonName)
@section('hide_floating_whatsapp', '1')

@section('content')
<div class="max-w-xl mx-auto px-4 py-8 sm:py-12">

    <!-- Status Header Card -->
    <div class="bg-white rounded-3xl border border-slate-200/90 shadow-[0_12px_40px_rgba(15,23,42,0.06)] p-6 sm:p-8 text-center relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-2 bg-gradient-to-r from-[#0284c7] to-[#06b6d4]"></div>

        @if($appointment->status === \App\Enums\AppointmentStatus::CONFIRMED)
            <div class="w-16 h-16 rounded-full bg-sky-50 text-[#0284c7] mx-auto flex items-center justify-center mb-3 border border-sky-100">
                <i data-lucide="check-circle" class="w-8 h-8"></i>
            </div>
            <span class="inline-block px-3 py-1 rounded-full text-xs font-bold bg-sky-50 text-[#0284c7] uppercase tracking-wider mb-2 border border-sky-200/70">
                Reserva Confirmada
            </span>
            <h2 class="text-2xl font-extrabold text-slate-900 tracking-tight">Tu cupo está asegurado</h2>
            <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
                Hemos reservado tu cupo de lavado en {{ $salonName }}. Coordinaremos la recogida de tu casco por WhatsApp.
            </p>
        @elseif($appointment->status === \App\Enums\AppointmentStatus::PENDING_VERIFICATION)
            <div class="w-16 h-16 rounded-full bg-amber-50 text-amber-600 mx-auto flex items-center justify-center mb-3 border border-amber-100">
                <i data-lucide="clock" class="w-8 h-8"></i>
            </div>
            <span class="inline-block px-3 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-700 uppercase tracking-wider mb-2 border border-amber-200">
                Pendiente de Verificación
            </span>
            <h2 class="text-2xl font-extrabold text-slate-900 tracking-tight">Solicitud recibida</h2>
            <p class="text-xs text-slate-500 mt-1.5">{{ $salonName }} validará tu reserva en breve y te confirmará por WhatsApp.</p>
        @elseif($appointment->status === \App\Enums\AppointmentStatus::CANCELLED)
            <div class="w-16 h-16 rounded-full bg-rose-50 text-rose-600 mx-auto flex items-center justify-center mb-3 border border-rose-100">
                <i data-lucide="x-circle" class="w-8 h-8"></i>
            </div>
            <span class="inline-block px-3 py-1 rounded-full text-xs font-bold bg-rose-50 text-rose-700 uppercase tracking-wider mb-2 border border-rose-200">
                Reserva Cancelada
            </span>
            <h2 class="text-2xl font-extrabold text-slate-900 tracking-tight">Esta reserva fue cancelada</h2>
            <p class="text-xs text-slate-500 mt-1.5">El cupo previamente reservado ha sido liberado en la agenda.</p>
        @else
            <div class="w-16 h-16 rounded-full bg-slate-100 text-slate-800 mx-auto flex items-center justify-center mb-3">
                <i data-lucide="calendar" class="w-8 h-8"></i>
            </div>
            <span class="inline-block px-3 py-1 rounded-full text-xs font-bold bg-slate-100 text-slate-700 uppercase tracking-wider mb-2 border border-slate-200">
                {{ $appointment->status->label() }}
            </span>
            <h2 class="text-2xl font-extrabold text-slate-900 tracking-tight">Estado de tu Reserva</h2>
        @endif

        <!-- Appointment Number Badge -->
        <div class="mt-6 py-3 px-4 rounded-2xl bg-slate-50 border border-slate-200/80 flex items-center justify-between">
            <span class="text-xs text-slate-500 font-semibold uppercase tracking-wide">Código de Reserva:</span>
            <span class="font-mono font-extrabold text-base text-slate-900 tracking-wider">{{ $appointment->appointment_number }}</span>
        </div>

        <!-- Details Card -->
        <div class="mt-6 text-left space-y-3 text-xs border-t border-slate-100 pt-6">
            <div class="flex justify-between items-center gap-4">
                <span class="text-slate-500">Cliente:</span>
                <span class="font-bold text-slate-900 text-right">{{ $appointment->client_name }}</span>
            </div>
            <div class="flex justify-between items-center gap-4">
                <span class="text-slate-500">Servicio:</span>
                <span class="font-bold text-[#0284c7] text-sm text-right">{{ $appointment->service?->name ?? 'Lavado de Casco' }}</span>
            </div>
            <div class="flex justify-between items-center gap-4">
                <span class="text-slate-500">Fecha de Recogida:</span>
                <span class="font-bold text-slate-800 text-right">{{ $appointment->appointment_date->translatedFormat('l, d \d\e F \d\e Y') }}</span>
            </div>
            <div class="flex justify-between items-center gap-4">
                <span class="text-slate-500">Horario de Recogida:</span>
                <span class="font-bold text-slate-800 text-right">A partir de las {{ $appointment->formatted_start_time }} (se coordina por WhatsApp)</span>
            </div>

            @if($hasDeposit)
                <div class="flex justify-between items-center pt-2 border-t border-slate-100">
                    <span class="text-slate-500">Abono Recibido:</span>
                    <span class="font-bold text-[#0284c7]">${{ number_format($appointment->deposit_amount, 0, ',', '.') }} COP</span>
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-slate-500">Saldo Pendiente:</span>
                    <span class="font-bold text-slate-900">${{ number_format($appointment->balance_due, 0, ',', '.') }} COP</span>
                </div>
            @else
                <div class="flex justify-between items-center pt-2 border-t border-slate-100">
                    <span class="text-slate-500">Valor del Servicio:</span>
                    <span class="font-extrabold text-slate-900 text-sm">${{ number_format($appointment->total_amount, 0, ',', '.') }} COP</span>
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-slate-500">Modalidad de Pago:</span>
                    <span class="font-semibold text-emerald-700">Pago contra entrega</span>
                </div>
            @endif
        </div>

        @if(session('status_message'))
            <div class="mt-4 p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200 text-xs text-emerald-800 font-semibold text-center">
                {{ session('status_message') }}
            </div>
        @endif

        @if($errors->has('cancellation_error'))
            <div class="mt-4 p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-800 font-semibold text-center">
                {{ $errors->first('cancellation_error') }}
            </div>
        @endif

        @if($errors->has('cancellation_reason'))
            <div class="mt-4 p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-800 font-semibold text-center">
                {{ $errors->first('cancellation_reason') }}
            </div>
        @endif

        <!-- Cancelled State Details -->
        @if($appointment->status === \App\Enums\AppointmentStatus::CANCELLED)
            <div class="mt-6 p-4 rounded-2xl bg-rose-50/70 border border-rose-200 text-left">
                <div class="text-xs font-bold text-rose-800 uppercase tracking-wider">
                    Motivo de la Cancelación
                </div>
                <p class="text-xs text-rose-900 mt-1.5 leading-relaxed font-medium">
                    "{{ $appointment->cancellation_reason ?: 'Cancelada por el cliente.' }}"
                </p>
                @if($appointment->cancelled_at)
                    <p class="text-[11px] text-rose-600/80 mt-2">
                        Fecha: {{ $appointment->cancelled_at->translatedFormat('d/m/Y \a \l\a\s h:i A') }}
                    </p>
                @endif
            </div>

            <div class="mt-6 space-y-2">
                <a href="{{ route('portal.reschedule-form', $appointment->appointment_number) }}"
                   class="w-full py-3 px-4 rounded-xl text-xs font-bold bg-[#0284c7] hover:bg-[#0369a1] text-white shadow-sm flex items-center justify-center gap-2 transition-colors">
                    <i data-lucide="calendar-sync" class="w-4 h-4"></i>
                    <span>Reprogramar para Otra Fecha</span>
                </a>
                <a href="{{ url('/') }}"
                   class="w-full py-2.5 px-4 rounded-xl text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 flex items-center justify-center gap-2 transition-colors">
                    <i data-lucide="calendar-plus" class="w-3.5 h-3.5"></i>
                    <span>Agendar un Servicio Nuevo</span>
                </a>
            </div>
        @else
            <!-- Active Appointment Actions -->

            @if($appointment->attendance_confirmed_at)
                <div class="mt-6 p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-center">
                    <div class="text-xs font-bold text-emerald-800 uppercase tracking-wider flex items-center justify-center gap-1.5">
                        <i data-lucide="check-check" class="w-4 h-4 text-emerald-600"></i>
                        <span>Recogida Confirmada</span>
                    </div>
                    <p class="text-xs text-emerald-700 mt-1">
                        Confirmaste tu servicio el {{ $appointment->attendance_confirmed_at->format('d/m/Y \a \l\a\s h:i A') }}.
                    </p>
                </div>
            @endif

            @php
                $ownerPhone = preg_replace('/\D/', '', $appointment->tenant?->whatsapp_number ?: ($appointment->tenant?->phone ?: '3106080402'));
                $waOwnerPhone = str_starts_with($ownerPhone, '57') ? $ownerPhone : '57' . $ownerPhone;
                $serviceLabel = $appointment->service?->name ?? 'Lavado de Casco';
                $dateLabel = $appointment->appointment_date
                    ? $appointment->appointment_date->locale('es')->isoFormat('dddd D [de] MMMM')
                    : '';
                $timeLabel = \App\Models\Appointment::formatTime12h($appointment->start_time);
                $waText = "*Confirmación de Servicio - {$salonName}*\n\n"
                    . "Hola {$salonName}, confirmo mi reserva para la recogida de mi casco:\n\n"
                    . "*Cliente:* {$appointment->client_name}\n"
                    . "*Servicio:* {$serviceLabel}\n"
                    . "*Fecha:* {$dateLabel}\n"
                    . "*Recogida:* A partir de las {$timeLabel}\n"
                    . "*Reserva:* #{$appointment->appointment_number}\n\n"
                    . "Quedo atento para coordinar la recogida.";
                $waUrl = "https://api.whatsapp.com/send?phone={$waOwnerPhone}&text=" . rawurlencode($waText);
            @endphp

            <!-- Confirmar Recogida + WhatsApp -->
            <div class="mt-6 space-y-3"
                 x-data="{
                    confirming: false,
                    confirmed: {{ $appointment->attendance_confirmed_at ? 'true' : 'false' }},
                    confirmedAt: @js($appointment->attendance_confirmed_at?->format('d/m/Y \a \l\a\s h:i A')),
                    waUrl: @js($waUrl),
                    async confirmAndOpenWhatsApp() {
                        if (this.confirming) return;
                        this.confirming = true;
                        const waWindow = window.open('about:blank', '_blank');
                        try {
                            const res = await fetch('{{ route('portal.confirm-attendance', $appointment->appointment_number) }}', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                                },
                                body: JSON.stringify({ token: '{{ $appointment->generateSecurityToken() }}' })
                            });
                            if (res.ok) {
                                const data = await res.json();
                                this.confirmed = true;
                                this.confirmedAt = data.attendance_confirmed_at || 'ahora';
                            }
                        } catch (e) {
                            console.error('Error confirmando servicio:', e);
                        } finally {
                            this.confirming = false;
                            if (waWindow) {
                                waWindow.location.href = this.waUrl;
                            } else {
                                window.location.href = this.waUrl;
                            }
                        }
                    }
                 }">
                @if(!$appointment->attendance_confirmed_at && !in_array($appointment->status, [\App\Enums\AppointmentStatus::COMPLETED, \App\Enums\AppointmentStatus::CANCELLED], true))
                    <div x-show="confirmed" x-cloak class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-center">
                        <div class="flex items-center justify-center gap-1.5 text-xs font-bold text-emerald-800 uppercase tracking-wider">
                            <span>Recogida Confirmada</span>
                        </div>
                        <p class="text-xs text-emerald-700 mt-1">
                            Confirmaste tu servicio el <span x-text="confirmedAt"></span>.
                        </p>
                    </div>

                    <button type="button"
                            @click="confirmAndOpenWhatsApp()"
                            :disabled="confirming"
                            class="w-full py-3.5 px-4 rounded-xl text-xs font-bold bg-[#25d366] text-white hover:bg-[#20bd5a] shadow-sm flex items-center justify-center gap-2 transition-colors cursor-pointer disabled:opacity-60">
                        <i data-lucide="message-circle" class="w-4 h-4"></i>
                        <span x-text="confirming ? 'Confirmando...' : (confirmed ? 'Coordinar Recogida por WhatsApp con {{ $salonName }}' : 'Confirmar y Coordinar por WhatsApp')"></span>
                    </button>
                @else
                    <a href="{{ $waUrl }}"
                       target="_blank"
                       class="w-full py-3.5 px-4 rounded-xl text-xs font-bold bg-[#25d366] text-white hover:bg-[#20bd5a] shadow-sm flex items-center justify-center gap-2 transition-colors">
                        <i data-lucide="message-circle" class="w-4 h-4"></i>
                        <span>Coordinar Recogida por WhatsApp con {{ $salonName }}</span>
                    </a>
                @endif
            </div>

            <!-- Client Cancellation & Reschedule Module -->
            @if($appointment->canBeCancelledByClient())
                <div x-data="{ openCancelModal: false, reason: '' }" class="mt-6 pt-5 border-t border-slate-100">
                    <div x-show="!openCancelModal" class="space-y-3">
                        <div class="p-4 rounded-2xl bg-sky-50/70 border border-sky-200/80 text-left">
                            <div class="flex items-center justify-between mb-1">
                                <span class="text-xs font-bold text-slate-800 uppercase tracking-wider flex items-center gap-1.5">
                                    <i data-lucide="calendar-sync" class="w-4 h-4 text-[#0284c7]"></i>
                                    ¿Necesitas cambiar la fecha de recogida?
                                </span>
                            </div>
                            <p class="text-xs text-slate-600 mb-3 leading-relaxed">
                                Puedes reprogramar el lavado de tu casco para otra fecha disponible sin ningún inconveniente.
                            </p>
                            <a href="{{ route('portal.reschedule-form', $appointment->appointment_number) }}"
                               class="w-full py-2.5 px-4 rounded-xl text-xs font-bold bg-[#0284c7] hover:bg-[#0369a1] text-white shadow-sm flex items-center justify-center gap-2 transition-all">
                                <i data-lucide="calendar-clock" class="w-3.5 h-3.5"></i>
                                <span>Cambiar Fecha de Recogida</span>
                            </a>
                        </div>

                        <div class="text-center pt-1">
                            <button type="button"
                                    @click="openCancelModal = true"
                                    class="text-xs text-slate-400 hover:text-rose-600 font-medium transition-colors inline-flex items-center gap-1.5 cursor-pointer">
                                <i data-lucide="calendar-x" class="w-3.5 h-3.5"></i>
                                <span>Cancelar esta reserva</span>
                            </button>
                        </div>
                    </div>

                    <!-- Collapsible Cancellation Box -->
                    <div x-show="openCancelModal" x-cloak class="p-5 rounded-2xl bg-rose-50/60 border border-rose-200 text-left">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-bold text-rose-800 uppercase tracking-wider">
                                Cancelar Mi Reserva
                            </span>
                            <button type="button" @click="openCancelModal = false" class="text-xs text-slate-400 hover:text-slate-600 font-medium">
                                Cerrar
                            </button>
                        </div>
                        <p class="text-xs text-slate-600 mb-3 leading-relaxed">
                            Para confirmar la cancelación, indícanos brevemente el motivo. Al enviar este formulario, tu cupo quedará disponible para otro motociclista.
                        </p>

                        <form action="{{ route('portal.cancel-appointment', $appointment->appointment_number) }}" method="POST" class="space-y-3">
                            @csrf
                            <div>
                                <label for="cancellation_reason" class="block text-xs font-semibold text-slate-700 mb-1">
                                    Motivo de cancelación <span class="text-rose-600">*</span>
                                </label>
                                <textarea id="cancellation_reason"
                                          name="cancellation_reason"
                                          x-model="reason"
                                          required
                                          minlength="5"
                                          maxlength="500"
                                          rows="3"
                                          placeholder="Ej: No estaré disponible para entregar el casco ese día..."
                                          class="w-full text-xs p-3 rounded-xl border border-rose-200 bg-white focus:ring-2 focus:ring-rose-400 focus:border-rose-400 outline-none transition-all placeholder:text-slate-400"></textarea>
                                <div class="flex justify-between items-center text-[11px] text-slate-400 mt-1">
                                    <span>Campo obligatorio (mín. 5 caracteres)</span>
                                    <span x-text="reason.length + '/500'"></span>
                                </div>
                            </div>

                            <div class="flex items-center gap-2 pt-1">
                                <button type="submit"
                                        :disabled="reason.trim().length < 5"
                                        :class="reason.trim().length < 5 ? 'opacity-50 cursor-not-allowed bg-rose-300' : 'bg-rose-600 hover:bg-rose-700 cursor-pointer'"
                                        class="flex-1 py-2.5 px-4 rounded-xl text-xs font-bold text-white shadow-sm transition-all text-center">
                                    Confirmar Cancelación
                                </button>
                                <button type="button"
                                        @click="openCancelModal = false"
                                        class="py-2.5 px-4 rounded-xl text-xs font-semibold bg-white border border-slate-200 text-slate-600 hover:bg-slate-50 transition-colors">
                                    Conservar Reserva
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            @else
                <div class="mt-6 pt-5 border-t border-slate-100">
                    <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 text-left">
                        <div class="text-xs font-bold text-slate-700 uppercase tracking-wider mb-1 flex items-center gap-1.5">
                            <i data-lucide="clock" class="w-3.5 h-3.5 text-slate-500"></i>
                            <span>Cambios o Cancelación (Menos de 24 horas)</span>
                        </div>
                        <p class="text-xs text-slate-600 leading-relaxed">
                            Faltan menos de 24 horas para tu fecha programada. Escríbenos directamente por WhatsApp para coordinar cualquier cambio o cancelación.
                        </p>
                        @php
                            $cancelAdminMsg = rawurlencode("Hola {$salonName}, necesito coordinar un cambio o cancelación de mi reserva #{$appointment->appointment_number} ({$serviceLabel}) para el día " . ($appointment->appointment_date ? $appointment->appointment_date->format('d/m/Y') : '') . ".");
                        @endphp
                        <div class="mt-3">
                            <a href="https://wa.me/{{ $waOwnerPhone }}?text={{ $cancelAdminMsg }}"
                               target="_blank"
                               class="inline-flex items-center justify-center w-full py-2.5 px-3 rounded-xl text-xs font-semibold bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 transition-colors gap-1.5">
                                <i data-lucide="message-circle" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>Escribir a {{ $salonName }} por WhatsApp</span>
                            </a>
                        </div>
                    </div>
                </div>
            @endif
        @endif
    </div>
</div>
@endsection
