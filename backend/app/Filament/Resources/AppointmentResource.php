<?php

namespace App\Filament\Resources;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceCategory;
use App\Filament\Resources\AppointmentResource\Pages;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class AppointmentResource extends Resource
{
    protected static ?string $model = Appointment::class;
    protected static bool $shouldRegisterNavigation = false;
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-calendar-days';
    protected static string | UnitEnum | null $navigationGroup = 'Agenda & Citas';
    protected static ?string $modelLabel = 'Cita / Reserva';
    protected static ?string $pluralModelLabel = 'Citas y Reservas';
    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::where('status', AppointmentStatus::PENDING_VERIFICATION)->count();
        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Calcula de inmediato el siguiente turno disponible para una fecha y servicio determinado.
     */
    public static function findNextAvailableSlot(Service $service, string $date): ?array
    {
        try {
            $availabilityService = app(\App\Services\BookingAvailabilityService::class);
            $slots = $availabilityService->getAvailableSlots($service, $date, false);

            if (!empty($slots)) {
                $firstSlot = $slots[0];
                $start = $firstSlot['start_time'] ?? (isset($firstSlot['start']) ? substr($firstSlot['start'], 0, 5) : '08:00');
                $end = $firstSlot['end_time'] ?? (isset($firstSlot['end']) ? substr($firstSlot['end'], 0, 5) : '09:00');

                return [
                    'start_time' => substr($start, 0, 5),
                    'end_time' => substr($end, 0, 5),
                ];
            }

            // Fallback: si no hay slots del algoritmo, colocarse tras la última cita activa de esa fecha
            $targetDate = \Carbon\Carbon::parse($date);
            $lastApt = Appointment::whereDate('appointment_date', $targetDate)
                ->whereNotIn('status', [AppointmentStatus::CANCELLED->value])
                ->orderBy('end_time', 'desc')
                ->first();

            if ($lastApt) {
                $startTimeStr = substr($lastApt->end_time, 0, 5);
                $start = \Carbon\Carbon::createFromFormat('H:i', $startTimeStr);
                $end = $start->copy()->addMinutes($service->duration_minutes);

                return [
                    'start_time' => $start->format('H:i'),
                    'end_time' => $end->format('H:i'),
                ];
            }

            // Si no hay citas, usar la apertura del negocio
            $schedule = \App\Models\WorkingSchedule::where('day_of_week', $targetDate->dayOfWeek)->first();
            $open = ($schedule && $schedule->open_time) ? substr($schedule->open_time, 0, 5) : '08:00';
            $start = \Carbon\Carbon::createFromFormat('H:i', $open);
            $end = $start->copy()->addMinutes($service->duration_minutes);

            return [
                'start_time' => $start->format('H:i'),
                'end_time' => $end->format('H:i'),
            ];
        } catch (\Throwable $e) {
            $start = '08:00';
            $end = \Carbon\Carbon::createFromFormat('H:i', '08:00')->addMinutes($service->duration_minutes)->format('H:i');
            return [
                'start_time' => $start,
                'end_time' => $end,
            ];
        }
    }

    public static function getFormComponents(): array
    {
        return [
            Grid::make(['default' => 1, 'lg' => 12])
                ->schema([
                    // Columna Izquierda: Clienta & Servicio (6 columnas)
                    Group::make([
                        Section::make('Datos de la Clienta')
                            ->description('Información de contacto para confirmaciones y recordatorios')
                            ->icon('heroicon-o-user')
                            ->compact()
                            ->schema([
                                Forms\Components\Hidden::make('customer_id'),

                                Forms\Components\Select::make('existing_client_selector')
                                    ->label('Buscar Clienta Frecuente')
                                    ->placeholder('Escribe nombre o celular para autocompletar...')
                                    ->searchable()
                                    ->getSearchResultsUsing(function (string $search): array {
                                        $search = trim($search);
                                        $cleanPhoneSearch = preg_replace('/[^0-9]/', '', $search);

                                        return Customer::query()
                                            ->where(function ($q) use ($search, $cleanPhoneSearch) {
                                                $q->where('name', 'like', "%{$search}%");
                                                if (!empty($cleanPhoneSearch)) {
                                                    $q->orWhere('phone', 'like', "%{$cleanPhoneSearch}%");
                                                }
                                                if (!empty($search)) {
                                                    $q->orWhere('email', 'like', "%{$search}%");
                                                }
                                            })
                                            ->orderBy('name')
                                            ->limit(50)
                                            ->get()
                                            ->mapWithKeys(function ($customer) {
                                                $email = $customer->email ?? '';
                                                $rawPhone = (string) $customer->phone;
                                                $cleanPhone = (str_starts_with($rawPhone, '57') && strlen($rawPhone) === 12)
                                                    ? substr($rawPhone, 2)
                                                    : $rawPhone;
                                                $displayPhone = strlen($cleanPhone) === 10 ? "+57 {$cleanPhone}" : "+{$cleanPhone}";
                                                $legacyBadge = $customer->is_legacy ? ' • ⭐ Clienta Frecuente' : '';
                                                $key = "{$customer->name}|{$cleanPhone}|{$email}|{$customer->id}";
                                                return [$key => "{$customer->name} ({$displayPhone}){$legacyBadge}"];
                                            })
                                            ->toArray();
                                    })
                                    ->options(function () {
                                        return Customer::query()
                                            ->orderBy('name')
                                            ->limit(100)
                                            ->get()
                                            ->mapWithKeys(function ($customer) {
                                                $email = $customer->email ?? '';
                                                $rawPhone = (string) $customer->phone;
                                                $cleanPhone = (str_starts_with($rawPhone, '57') && strlen($rawPhone) === 12)
                                                    ? substr($rawPhone, 2)
                                                    : $rawPhone;
                                                $displayPhone = strlen($cleanPhone) === 10 ? "+57 {$cleanPhone}" : "+{$cleanPhone}";
                                                $legacyBadge = $customer->is_legacy ? ' • ⭐ Clienta Frecuente' : '';
                                                $key = "{$customer->name}|{$cleanPhone}|{$email}|{$customer->id}";
                                                return [$key => "{$customer->name} ({$displayPhone}){$legacyBadge}"];
                                            })
                                            ->toArray();
                                    })
                                    ->getOptionLabelUsing(function ($value): ?string {
                                        if (empty($value)) return null;
                                        $parts = explode('|', $value);
                                        $name = $parts[0] ?? '';
                                        $phone = $parts[1] ?? '';
                                        $displayPhone = strlen($phone) === 10 ? "+57 {$phone}" : "+{$phone}";
                                        return "{$name} ({$displayPhone})";
                                    })
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, $set) {
                                        if ($state) {
                                             $parts = explode('|', $state);
                                             $set('client_name', $parts[0] ?? '');
                                             $set('client_phone', $parts[1] ?? '');
                                             $set('client_email', $parts[2] ?? '');
                                             if (!empty($parts[3])) {
                                                 $set('customer_id', (int) $parts[3]);
                                             }
                                        }
                                    })
                                    ->dehydrated(false)
                                    ->columnSpanFull()
                                    ->helperText('Selecciona una clienta para autocompletar automáticamente sus datos de contacto.'),

                                Forms\Components\TextInput::make('client_name')
                                    ->label('Nombre Completo')
                                    ->placeholder('Ej: Mariana Gómez')
                                    ->required()
                                    ->columnSpanFull(),

                                Forms\Components\TextInput::make('client_phone')
                                    ->label('Celular WhatsApp')
                                    ->placeholder('310 123 4567')
                                    ->tel()
                                    ->prefix('+57')
                                    ->required()
                                    ->dehydrateStateUsing(function ($state) {
                                        if (!$state) return null;
                                        $clean = preg_replace('/[^0-9]/', '', (string) $state);
                                        if (str_starts_with($clean, '57') && strlen($clean) === 12) {
                                            $clean = substr($clean, 2);
                                        }
                                        return $clean;
                                    }),

                                Forms\Components\TextInput::make('client_email')
                                    ->label('Correo Electrónico (Opcional)')
                                    ->placeholder('ejemplo@correo.com')
                                    ->email(),
                            ])->columns(['default' => 1, 'sm' => 2]),

                        Section::make('Programación del Servicio')
                            ->description('Fecha, horario y tratamiento de belleza')
                            ->icon('heroicon-o-clock')
                            ->compact()
                            ->schema([
                                Forms\Components\Select::make('service_id')
                                    ->label('Servicio Solicitado')
                                    ->placeholder('Selecciona un tratamiento del catálogo...')
                                    ->options(function () {
                                        $services = Service::where('is_active', true)
                                            ->orderBy('category')
                                            ->orderBy('sort_order')
                                            ->get();

                                        $options = [];
                                        foreach ($services as $service) {
                                            $catName = $service->category instanceof ServiceCategory
                                                ? $service->category->label()
                                                : ($service->category?->value ?? 'Otros Servicios');

                                            $price = '$' . number_format($service->base_price, 0, ',', '.');
                                            $deposit = '$' . number_format($service->deposit_amount, 0, ',', '.');
                                            $duration = $service->formatted_duration;

                                            $label = "{$service->name}   ({$duration})   •   Total: {$price} COP   •   Abono: {$deposit}";

                                            $options[$catName][$service->id] = $label;
                                        }

                                        return $options;
                                    })
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->reactive()
                                    ->columnSpanFull()
                                    ->default(fn () => Service::where('is_active', true)->orderBy('sort_order')->value('id'))
                                    ->afterStateUpdated(function ($state, $set, $get, $record = null) {
                                        if ($service = Service::find($state)) {
                                            $set('total_amount', $service->base_price);
                                            $set('deposit_amount', $service->deposit_amount);
                                            $paid = (float) ($get('deposit_paid') ?: 0);
                                            $set('balance_due', max(0, $service->base_price - $paid));

                                            if ($record && $record->exists && $get('start_time')) {
                                                try {
                                                    $parsed = \Carbon\Carbon::createFromFormat('H:i', substr($get('start_time'), 0, 5));
                                                    $set('end_time', $parsed->addMinutes($service->duration_minutes)->format('H:i'));
                                                } catch (\Throwable $e) {}
                                            } else {
                                                $date = $get('appointment_date') ?: now()->toDateString();
                                                $slot = static::findNextAvailableSlot($service, $date);
                                                if ($slot) {
                                                    $set('start_time', $slot['start_time']);
                                                    $set('end_time', $slot['end_time']);
                                                }
                                            }
                                        }
                                    }),

                                Forms\Components\DatePicker::make('appointment_date')
                                    ->label('Fecha de la Cita')
                                    ->default(now()->toDateString())
                                    ->required()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, $set, $get) {
                                        if ($state && ($serviceId = $get('service_id'))) {
                                            if ($service = Service::find($serviceId)) {
                                                $slot = static::findNextAvailableSlot($service, $state);
                                                if ($slot) {
                                                    $set('start_time', $slot['start_time']);
                                                    $set('end_time', $slot['end_time']);
                                                }
                                            }
                                        }
                                    })
                                    ->columnSpanFull(),

                                Forms\Components\Select::make('suggested_slot')
                                    ->label('Turnos Disponibles del Día (Selección Rápida)')
                                    ->placeholder('Selecciona un turno libre del catálogo...')
                                    ->options(function ($get) {
                                        $serviceId = $get('service_id');
                                        $date = $get('appointment_date') ?: now()->toDateString();
                                        if (!$serviceId || !($service = Service::find($serviceId))) {
                                            return [];
                                        }
                                        try {
                                            $slots = app(\App\Services\BookingAvailabilityService::class)->getAvailableSlots($service, $date, false);
                                            if (empty($slots)) {
                                                return [];
                                            }
                                            $options = [];
                                            $duration = (int) $service->duration_minutes;
                                            $durationFormatted = $duration >= 60
                                                ? (floor($duration / 60) . 'h ' . ($duration % 60 ? ($duration % 60 . 'm') : ''))
                                                : "{$duration} min";

                                            foreach ($slots as $slot) {
                                                $startCarbon = \Carbon\Carbon::createFromFormat('H:i', $slot['start_time']);
                                                $group = $startCarbon->hour < 12
                                                    ? 'Mañana (8:00 AM – 12:00 PM)'
                                                    : 'Tarde (12:00 PM – 6:00 PM)';

                                                $key = "{$slot['start_time']}|{$slot['end_time']}";
                                                $label = "{$slot['start_formatted']} – {$slot['end_formatted']} ({$durationFormatted})";
                                                $options[$group][$key] = $label;
                                            }
                                            return $options;
                                        } catch (\Throwable $e) {
                                            return [];
                                        }
                                    })
                                    ->searchable()
                                    ->preload()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, $set) {
                                        if ($state) {
                                            $parts = explode('|', $state);
                                            $set('start_time', $parts[0] ?? null);
                                            $set('end_time', $parts[1] ?? null);
                                        }
                                    })
                                    ->dehydrated(false)
                                    ->columnSpanFull()
                                    ->helperText('Horarios calculados según la duración del tratamiento y espacios libres. Al elegir uno, se sincronizan las horas de inicio y fin.'),

                                Forms\Components\TimePicker::make('start_time')
                                    ->label('Hora de Inicio')
                                    ->seconds(false)
                                    ->required()
                                    ->default(function ($get) {
                                        $serviceId = $get('service_id') ?: Service::where('is_active', true)->orderBy('sort_order')->value('id');
                                        $date = $get('appointment_date') ?: now()->toDateString();
                                        if ($serviceId && ($service = Service::find($serviceId))) {
                                            $slot = static::findNextAvailableSlot($service, $date);
                                            return $slot['start_time'] ?? '08:00';
                                        }
                                        return '08:00';
                                    })
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, $set, $get) {
                                        if ($state && ($serviceId = $get('service_id'))) {
                                            if ($service = Service::find($serviceId)) {
                                                try {
                                                    $parsed = \Carbon\Carbon::createFromFormat('H:i', substr($state, 0, 5));
                                                    $set('end_time', $parsed->addMinutes($service->duration_minutes)->format('H:i'));
                                                } catch (\Exception $e) {}
                                            }
                                        }
                                    })
                                    ->rules([
                                        function ($get, $record = null) {
                                            return function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                                if (!$value) {
                                                    return;
                                                }

                                                $status = $get('status');
                                                if ($status === AppointmentStatus::CANCELLED->value || $status === AppointmentStatus::CANCELLED) {
                                                    return;
                                                }

                                                $date = $get('appointment_date');
                                                if (!$date) {
                                                    return;
                                                }

                                                $endTime = $get('end_time');
                                                if (!$endTime && ($serviceId = $get('service_id'))) {
                                                    if ($service = Service::find($serviceId)) {
                                                        try {
                                                            $endTime = \Carbon\Carbon::parse($value)->addMinutes($service->duration_minutes)->format('H:i');
                                                        } catch (\Throwable $e) {}
                                                    }
                                                }

                                                if (!$endTime) {
                                                    return;
                                                }

                                                $conflict = Appointment::findConflicting($date, $value, $endTime, $record?->id);

                                                if ($conflict) {
                                                    $conflictStart = substr($conflict->start_time, 0, 5);
                                                    $conflictEnd = substr($conflict->end_time, 0, 5);
                                                    $conflictClient = $conflict->client_name ?: 'otra clienta';
                                                    $conflictStatus = $conflict->status instanceof AppointmentStatus ? $conflict->status->label() : ($conflict->status ?? 'activa');
                                                    $fail("Horario no disponible: ya existe una cita en este horario ({$conflictStart} - {$conflictEnd}) para {$conflictClient} [{$conflictStatus}]. Por favor selecciona otro horario o fecha.");
                                                }
                                            };
                                        },
                                    ]),

                                Forms\Components\TimePicker::make('end_time')
                                    ->label('Hora de Finalización')
                                    ->seconds(false)
                                    ->required()
                                    ->default(function ($get) {
                                        $serviceId = $get('service_id') ?: Service::where('is_active', true)->orderBy('sort_order')->value('id');
                                        $date = $get('appointment_date') ?: now()->toDateString();
                                        if ($serviceId && ($service = Service::find($serviceId))) {
                                            $slot = static::findNextAvailableSlot($service, $date);
                                            return $slot['end_time'] ?? '09:00';
                                        }
                                        return '09:00';
                                    })
                                    ->rules([
                                        function ($get, $record = null) {
                                            return function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                                if (!$value) {
                                                    return;
                                                }

                                                $startTime = $get('start_time');
                                                if ($startTime) {
                                                    try {
                                                        $start = \Carbon\Carbon::parse($startTime);
                                                        $end = \Carbon\Carbon::parse($value);
                                                        if ($end->lte($start)) {
                                                            $fail('La hora de finalización debe ser posterior a la hora de inicio.');
                                                            return;
                                                        }
                                                    } catch (\Throwable $e) {}
                                                }

                                                $status = $get('status');
                                                if ($status === AppointmentStatus::CANCELLED->value || $status === AppointmentStatus::CANCELLED) {
                                                    return;
                                                }

                                                $date = $get('appointment_date');
                                                if (!$date || !$startTime) {
                                                    return;
                                                }

                                                $conflict = Appointment::findConflicting($date, $startTime, $value, $record?->id);
                                                if ($conflict) {
                                                    $conflictStart = substr($conflict->start_time, 0, 5);
                                                    $conflictEnd = substr($conflict->end_time, 0, 5);
                                                    $conflictClient = $conflict->client_name ?: 'otra clienta';
                                                    $fail("Horario en conflicto: la duración seleccionada colisiona con la cita de {$conflictClient} ({$conflictStart} - {$conflictEnd}).");
                                                }
                                            };
                                        },
                                    ]),
                            ])->columns(['default' => 1, 'sm' => 2]),
                    ])->columnSpan(['default' => 12, 'lg' => 6]),

                    // Columna Derecha: Estado, Finanzas y Comprobante (6 columnas)
                    Group::make([
                        Section::make('Estado y Liquidación de Pagos')
                            ->description('Control financiero, estado de la cita y abonos')
                            ->icon('heroicon-o-banknotes')
                            ->compact()
                            ->schema([
                                Forms\Components\Select::make('status')
                                    ->label('Estado de la Cita')
                                    ->options(collect(AppointmentStatus::cases())->mapWithKeys(fn ($st) => [$st->value => $st->label()]))
                                    ->default(AppointmentStatus::PENDING_CONFIRMATION->value)
                                    ->required()
                                    ->columnSpanFull(),

                                Forms\Components\Select::make('payment_method')
                                    ->label('Método de Abono')
                                    ->options(collect(PaymentMethod::cases())->mapWithKeys(fn ($pm) => [$pm->value => $pm->label()]))
                                    ->default(PaymentMethod::CASH_AT_LOCATION->value)
                                    ->columnSpanFull(),

                                Forms\Components\TextInput::make('total_amount')
                                    ->label('Total del Servicio')
                                    ->numeric()
                                    ->prefix('$')
                                    ->required()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, $set, $get) {
                                        $paid = (float) ($get('deposit_paid') ?: 0);
                                        $set('balance_due', max(0, (float) $state - $paid));
                                    }),

                                Forms\Components\TextInput::make('deposit_amount')
                                    ->label('Abono Requerido')
                                    ->numeric()
                                    ->prefix('$')
                                    ->required(),

                                Forms\Components\TextInput::make('deposit_paid')
                                    ->label('Abono Recibido')
                                    ->numeric()
                                    ->prefix('$')
                                    ->default(0)
                                    ->reactive()
                                    ->hintAction(
                                        Action::make('applyDeposit')
                                            ->label('Abono Requerido')
                                            ->icon('heroicon-m-sparkles')
                                            ->tooltip('Copiar el valor de Abono Requerido a Abono Recibido')
                                            ->action(function ($set, $get) {
                                                $dep = (float) ($get('deposit_amount') ?: 0);
                                                $total = (float) ($get('total_amount') ?: 0);
                                                $set('deposit_paid', $dep);
                                                $set('balance_due', max(0, $total - $dep));
                                            })
                                    )
                                    ->afterStateUpdated(function ($state, $set, $get) {
                                        $total = (float) ($get('total_amount') ?: 0);
                                        $set('balance_due', max(0, $total - (float) $state));
                                    }),

                                Forms\Components\TextInput::make('balance_due')
                                    ->label('Saldo Pendiente')
                                    ->numeric()
                                    ->prefix('$')
                                    ->default(0)
                                    ->readOnly()
                                    ->extraInputAttributes(['class' => 'font-bold text-teal-700 bg-slate-50']),

                                Forms\Components\FileUpload::make('deposit_proof_image')
                                    ->label('Comprobante Nequi (Opcional)')
                                    ->image()
                                    ->directory('receipts')
                                    ->disk('public')
                                    ->visibility('public')
                                    ->columnSpanFull(),

                                Forms\Components\Textarea::make('verification_notes')
                                    ->label('Notas de Verificación (Opcional)')
                                    ->placeholder('Ej: Abono registrado en caja o cuenta Nequi')
                                    ->rows(2)
                                    ->columnSpanFull(),
                            ])->columns(['default' => 1, 'sm' => 2]),
                    ])->columnSpan(['default' => 12, 'lg' => 6]),
                ]),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(static::getFormComponents());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('client_name')
                    ->label('Clienta')
                    ->weight('bold')
                    ->searchable(['client_name', 'client_phone', 'appointment_number'])
                    ->description(function (Appointment $record): string {
                        $phone = $record->client_phone ? "+57 {$record->client_phone}" : '';
                        $code = $record->appointment_number ? "#{$record->appointment_number}" : '';
                        $loyalty = $record->isClientNew() ? '✨ Nueva' : '⭐ Registrada';
                        $parts = array_filter([$loyalty, $phone, $code]);
                        return implode(' • ', $parts);
                    })
                    ->wrap(),

                TextColumn::make('service.name')
                    ->label('Servicio')
                    ->searchable()
                    ->description(fn (Appointment $record): string => $record->service?->formatted_duration ?? '')
                    ->wrap(),

                TextColumn::make('appointment_date')
                    ->label('Fecha & Hora')
                    ->date('d/m/Y')
                    ->badge()
                    ->color('primary')
                    ->description(fn (Appointment $record): string => substr($record->start_time, 0, 5) . ' - ' . substr($record->end_time, 0, 5))
                    ->grow(false),

                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (AppointmentStatus $state): string => $state->color())
                    ->formatStateUsing(fn (AppointmentStatus $state): string => $state->label())
                    ->description(fn (Appointment $record): ?string => $record->attendance_confirmed_at ? '✓ Asist. confirmada' : null)
                    ->grow(false),

                TextColumn::make('deposit_paid')
                    ->label('Abono Recibido')
                    ->money('COP', locale: 'es_CO')
                    ->weight('bold')
                    ->color('success')
                    ->description(fn (Appointment $record): string => "Saldo: $" . number_format($record->balance_due, 0, ',', '.'))
                    ->grow(false),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Filtrar por Estado')
                    ->options(collect(AppointmentStatus::cases())->mapWithKeys(fn ($st) => [$st->value => $st->label()])),
                SelectFilter::make('service_id')
                    ->label('Filtrar por Servicio')
                    ->relationship('service', 'name'),
                Tables\Filters\Filter::make('clientas_nuevas')
                    ->label('✨ Solo Clientas Nuevas')
                    ->query(fn (Builder $query) => $query->whereHas('customer', fn ($q) => $q->has('appointments', '<=', 1))),
                Tables\Filters\Filter::make('clientas_registradas')
                    ->label('⭐ Solo Clientas Registradas / Recurrentes')
                    ->query(fn (Builder $query) => $query->whereHas('customer', fn ($q) => $q->has('appointments', '>=', 2))),
            ])
            ->filtersTriggerAction(function ($action) {
                return $action
                    ->badge(fn ($table) => $table->getActiveFiltersCount() > 0 ? (string) $table->getActiveFiltersCount() : null);
            })
            ->recordAction('viewDetails')
            ->actions([
                // 1. Ver Detalle Informativo (Modal de Solo Lectura)
                Action::make('viewDetails')
                    ->label('Ver información de la cita')
                    ->tooltip('Ver detalles de la cita')
                    ->icon('heroicon-o-eye')
                    ->color('info')
                    ->iconButton()
                    ->size('sm')
                    ->modalHeading(fn (Appointment $record) => "Detalle de Cita — #{$record->appointment_number}")
                    ->modalContent(fn (Appointment $record) => view('admin.appointments.modal-view-details', ['appointment' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalWidth(\Filament\Support\Enums\Width::FiveExtraLarge),

                // 2. Botón 1 Clic: Validar Comprobante Nequi
                Action::make('verifyNequi')
                    ->label('Aprobar comprobante Nequi')
                    ->tooltip('Aprobar abono Nequi')
                    ->icon('heroicon-o-camera')
                    ->color('warning')
                    ->iconButton()
                    ->size('sm')
                    ->visible(fn (Appointment $record) => $record->status === AppointmentStatus::PENDING_VERIFICATION)
                    ->modalHeading(fn (Appointment $record) => "Validación de Transferencia Nequi — #{$record->appointment_number}")
                    ->modalContent(fn (Appointment $record) => view('admin.appointments.modal-nequi-receipt', ['appointment' => $record]))
                    ->form([
                        Forms\Components\Textarea::make('verification_notes')
                            ->label('Nota de Aprobación (Opcional)')
                            ->placeholder('Ej: Comprobante verificado en cuenta Nequi'),
                    ])
                    ->action(function (Appointment $record, array $data): void {
                        $record->update([
                            'status' => AppointmentStatus::CONFIRMED,
                            'deposit_paid' => $record->deposit_amount,
                            'balance_due' => $record->total_amount - $record->deposit_amount,
                            'verified_at' => now(),
                            'verification_notes' => $data['verification_notes'] ?? 'Comprobante aprobado por Paola',
                        ]);

                        try {
                            app(\App\Services\WhatsAppNotificationService::class)->sendDepositApproved($record);
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning("Error enviando WhatsApp de aprobación: " . $e->getMessage());
                        }

                        \Filament\Notifications\Notification::make()
                            ->title('Abono Nequi Aprobado')
                            ->body("La cita #{$record->appointment_number} ha sido confirmada y se notificó por WhatsApp a {$record->client_name}.")
                            ->success()
                            ->send();
                    })
                    ->modalSubmitActionLabel('Aprobar Abono y Confirmar Cita')
                    ->modalCancelActionLabel('Cerrar')
                    ->modalWidth(\Filament\Support\Enums\Width::Large),

                // 2.3. Botón Gateway WhatsApp: Envío automático silencioso
                Action::make('sendWhatsAppGateway')
                    ->label('Enviar Recordatorio por Gateway')
                    ->tooltip('Enviar recordatorio automático vía Evolution API')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('info')
                    ->iconButton()
                    ->size('sm')
                    ->visible(fn (Appointment $record) => !empty($record->client_phone) && $record->status !== AppointmentStatus::CANCELLED)
                    ->requiresConfirmation()
                    ->modalHeading('¿Enviar recordatorio por WhatsApp?')
                    ->modalDescription(fn (Appointment $record) => "Se enviará el recordatorio con enlace de confirmación al número {$record->client_phone}.")
                    ->action(function (Appointment $record): void {
                        $sent = app(\App\Services\WhatsAppNotificationService::class)->sendReminder24h($record);
                        if ($sent) {
                            \Filament\Notifications\Notification::make()
                                ->title('Recordatorio Despachado')
                                ->body("Mensaje enviado por WhatsApp a {$record->client_name}.")
                                ->success()
                                ->send();
                        } else {
                            \Filament\Notifications\Notification::make()
                                ->title('Gateway Sin Conexión')
                                ->body("El Gateway local no respondió. El mensaje quedó en el log de Laravel o puedes usar el botón de WhatsApp Web directo.")
                                ->warning()
                                ->send();
                        }
                    }),

                // 2.5. Botón Directo WhatsApp: Abrir chat con mensaje predefinido en 1 Clic
                Action::make('sendWhatsAppDirect')
                    ->label('Abrir en WhatsApp Web')
                    ->tooltip('Abrir WhatsApp Web con mensaje de recordatorio pre-rellenado')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('success')
                    ->iconButton()
                    ->size('sm')
                    ->visible(fn (Appointment $record) => !empty($record->client_phone) && $record->status !== AppointmentStatus::CANCELLED)
                    ->url(function (Appointment $record): string {
                        $phone = preg_replace('/\D/', '', $record->client_phone);
                        if (strlen($phone) === 10 && str_starts_with($phone, '3')) {
                            $phone = '57' . $phone;
                        }
                        $clientName = explode(' ', trim($record->client_name))[0];
                        $date = \Carbon\Carbon::parse($record->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
                        $time = Appointment::formatTime12h($record->start_time);
                        $balance = number_format($record->balance_due, 0, ',', '.');
                        $confirmUrl = url("/reserva/confirmar/{$record->appointment_number}");

                        $text = "✨ *¡Hola {$clientName}!* Te saludamos de *Paola Aguilera Belleza & Estética*.\n\n"
                            . "Te recordamos tu cita para el *{$date}* a las *{$time}* ({$record->service?->name}).\n"
                            . "Saldo pendiente en local: \${$balance} COP.\n\n"
                            . "¿Nos confirmas tu asistencia? Toca aquí:\n{$confirmUrl}";

                        return 'https://web.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode($text);
                    })
                    ->openUrlInNewTab(),

                // 3. Botón: Rechazar Comprobante Nequi
                Action::make('rejectNequi')
                    ->label('Rechazar comprobante Nequi')
                    ->tooltip('Rechazar comprobante Nequi')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->iconButton()
                    ->size('sm')
                    ->visible(fn (Appointment $record) => $record->status === AppointmentStatus::PENDING_VERIFICATION)
                    ->form([
                        Forms\Components\Textarea::make('cancellation_reason')
                            ->label('Motivo del Rechazo')
                            ->placeholder('Ej: Comprobante no legible o valor inferior al abono')
                            ->required(),
                    ])
                    ->action(function (Appointment $record, array $data): void {
                        $record->update([
                            'status' => AppointmentStatus::CANCELLED,
                            'cancellation_reason' => $data['cancellation_reason'],
                            'cancelled_at' => now(),
                        ]);

                        try {
                            app(\App\Services\WhatsAppNotificationService::class)->sendDepositRejected($record, $data['cancellation_reason']);
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning("Error enviando WhatsApp de rechazo: " . $e->getMessage());
                        }

                        \Filament\Notifications\Notification::make()
                            ->title('Comprobante Rechazado')
                            ->body("La cita fue cancelada y se notificó el motivo por WhatsApp a la clienta.")
                            ->warning()
                            ->send();
                    })
                    ->modalSubmitActionLabel('Rechazar Comprobante y Cancelar Cita'),

                // 4. Marcar como completada en el local
                Action::make('complete')
                    ->label('Marcar como completada')
                    ->tooltip('Marcar como completada en el local')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->iconButton()
                    ->size('sm')
                    ->visible(fn (Appointment $record) => in_array($record->status, [AppointmentStatus::CONFIRMED, AppointmentStatus::IN_PROGRESS]))
                    ->requiresConfirmation()
                    ->modalHeading('¿Completar servicio y confirmar cobro de saldo?')
                    ->action(function (Appointment $record): void {
                        $record->update([
                            'status' => AppointmentStatus::COMPLETED,
                            'balance_due' => 0,
                        ]);
                    }),

                // 5. Cancelar Cita (Acción Directa de Administración)
                Action::make('cancelAppointment')
                    ->label('Cancelar Cita')
                    ->tooltip('Cancelar esta cita (Administrador)')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->iconButton()
                    ->size('sm')
                    ->visible(fn (Appointment $record) => !in_array($record->status, [AppointmentStatus::CANCELLED, AppointmentStatus::COMPLETED]))
                    ->modalHeading(fn (Appointment $record) => "Cancelar Cita — #{$record->appointment_number}")
                    ->modalDescription('Como administrador puedes cancelar la cita en cualquier momento ingresando el motivo.')
                    ->form([
                        Forms\Components\Textarea::make('cancellation_reason')
                            ->label('Motivo de Cancelación')
                            ->placeholder('Ej: Clienta solicitó cancelación telefónica, o fuerza mayor en el local')
                            ->required()
                            ->rows(3),
                    ])
                    ->action(function (Appointment $record, array $data): void {
                        $record->update([
                            'status' => AppointmentStatus::CANCELLED,
                            'cancellation_reason' => $data['cancellation_reason'],
                            'cancelled_at' => now(),
                        ]);

                        try {
                            app(\App\Services\WhatsAppNotificationService::class)->sendAppointmentCancelled($record, $data['cancellation_reason']);
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning("Error enviando WhatsApp de cancelación: " . $e->getMessage());
                        }

                        \Filament\Notifications\Notification::make()
                            ->title('Cita Cancelada')
                            ->body("La cita #{$record->appointment_number} ha sido cancelada y se notificó a la clienta.")
                            ->danger()
                            ->send();
                    })
                    ->modalSubmitActionLabel('Confirmar Cancelación de la Cita')
                    ->modalCancelActionLabel('Regresar'),

                // 6. Edición técnica si se requiere
                EditAction::make()
                    ->label('Editar cita')
                    ->tooltip('Modificar datos de la reserva')
                    ->icon('heroicon-o-pencil-square')
                    ->color('gray')
                    ->iconButton()
                    ->size('sm')
                    ->modalHeading('Modificar Cita / Reserva')
                    ->modalWidth(\Filament\Support\Enums\Width::SevenExtraLarge),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAppointments::route('/'),
        ];
    }
}
