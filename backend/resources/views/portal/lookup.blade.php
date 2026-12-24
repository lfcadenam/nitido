@extends('portal.layout')

@section('title', 'Consultar mi Cita | Paola Aguilera')

@section('content')
<div class="max-w-md mx-auto px-4 py-10">
    <div class="text-center mb-6">
        <div class="w-12 h-12 rounded-2xl bg-[#FAF2F4] text-[#8E4D5E] mx-auto flex items-center justify-center mb-2 shadow-xs border border-[#EFEAE6]">
            <i data-lucide="search" class="w-6 h-6"></i>
        </div>
        <h2 class="text-2xl font-bold text-[#2D2327]">Consulta tu Reserva</h2>
        <p class="text-xs text-slate-500 mt-1">Ingresa tu número de cita (ej: PA-2609...) o número de celular</p>
    </div>

    <!-- Search Form -->
    <form action="{{ url('/reserva/consulta') }}" method="GET" class="bg-white p-5 rounded-2xl border border-[#EFEAE6] shadow-sm mb-6">
        <div>
            <label class="block text-xs font-bold text-[#2D2327] uppercase mb-1">N° Cita o Celular</label>
            <div class="relative">
                <input type="text" name="search" value="{{ $search ?? '' }}" required placeholder="PA-2609... o 310..."
                       class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm focus:outline-none focus:ring-2 focus:ring-[#8E4D5E]/20 focus:border-[#8E4D5E]">
            </div>
        </div>
        <button type="submit" class="w-full mt-4 py-2.5 rounded-xl text-xs font-bold bg-[#8E4D5E] text-white hover:bg-[#793E4C] transition-colors shadow-md shadow-xs">
            Buscar Cita
        </button>
    </form>

    @if(!empty($search))
        @if(isset($appointments) && $appointments->isNotEmpty())
            <div class="space-y-4">
                @if($appointments->count() > 1)
                    <div class="flex items-center justify-between px-1 text-xs text-slate-500 font-semibold">
                        <span>Se encontraron {{ $appointments->count() }} citas</span>
                    </div>
                @endif
                @foreach($appointments as $appointment)
                    <div class="bg-white p-5 rounded-2xl border border-[#EFEAE6] shadow-md">
                        <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                            <span class="text-xs font-bold font-mono text-[#2D2327]">{{ $appointment->appointment_number }}</span>
                            <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-[#FAF2F4] text-[#8E4D5E] border border-[#EFEAE6]">
                                {{ $appointment->status->label() }}
                            </span>
                        </div>
                        <div class="py-3 space-y-2 text-xs">
                            <p><span class="text-slate-400">Servicio:</span> <span class="font-bold text-slate-800">{{ $appointment->service->name }}</span></p>
                            <p><span class="text-slate-400">Fecha:</span> <span class="font-semibold text-slate-800">{{ $appointment->appointment_date->toDateString() }} ({{ $appointment->formatted_time_range }})</span></p>
                            <p><span class="text-slate-400">Saldo en local:</span> <span class="font-bold text-[#2D2327]">${{ number_format($appointment->balance_due, 0, ',', '.') }} COP</span></p>
                        </div>
                        <div class="mt-3 flex gap-2">
                            <a href="{{ url('/reserva/confirmacion/' . $appointment->appointment_number) }}"
                               class="flex-1 text-center py-2.5 rounded-xl text-xs font-bold bg-[#FAF2F4] hover:bg-[#ccfbf1] text-[#2D2327] border border-[#EFEAE6] transition-colors">
                                Ver Comprobante Digital →
                            </a>
                            @if($appointment->canBeRescheduledByClient())
                                <a href="{{ route('portal.reschedule-form', $appointment->appointment_number) }}"
                                   class="py-2.5 px-3 rounded-xl text-xs font-bold bg-[#00C975] hover:bg-[#00A862] text-white shadow-xs transition-colors flex items-center justify-center gap-1"
                                   title="Reagendar fecha u hora">
                                    <i data-lucide="calendar-sync" class="w-3.5 h-3.5"></i>
                                    <span>Reagendar</span>
                                </a>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <div class="text-center py-6 bg-white rounded-2xl border border-[#EFEAE6] text-xs text-slate-500">
                No encontramos ninguna cita con el criterio: <strong>{{ $search }}</strong>
            </div>
        @endif
    @endif
</div>
@endsection
