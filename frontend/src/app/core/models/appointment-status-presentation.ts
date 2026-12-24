import { AppointmentStatus } from './admin-appointment.models';

export interface AppointmentStatusPresentation {
  status: AppointmentStatus;
  label: string;
  badgeClass: string;
  calendarClass: string;
  dotClass: string;
}

const AMBER_BADGE_CLASS = 'bg-amber-50 text-amber-800 border border-amber-200';
const AMBER_CALENDAR_CLASS =
  'bg-amber-50/95 border-amber-300 text-amber-950 border-l-[3px] border-l-amber-500 hover:bg-amber-100/90';

const EMERALD_BADGE_CLASS = 'bg-emerald-50 text-emerald-700 border border-emerald-200';
const EMERALD_CALENDAR_CLASS =
  'bg-emerald-50/95 border-emerald-300 text-emerald-950 border-l-[3px] border-l-emerald-500 hover:bg-emerald-100/90';

const ATTENDANCE_COLOR_STATUSES = new Set<string>([
  'PENDING_CONFIRMATION',
  'CONFIRMED',
]);

export const APPOINTMENT_STATUS_PRESENTATIONS: AppointmentStatusPresentation[] = [
  {
    status: 'PENDING_CONFIRMATION',
    label: 'Pendiente de confirmación',
    badgeClass: AMBER_BADGE_CLASS,
    calendarClass: AMBER_CALENDAR_CLASS,
    dotClass: 'bg-amber-500'
  },
  {
    status: 'PENDING_DEPOSIT',
    label: 'Pendiente de abono',
    badgeClass: 'bg-sky-50 text-sky-700 border border-sky-200',
    calendarClass: 'bg-sky-50/95 border-sky-300 text-sky-950 border-l-[3px] border-l-sky-500 hover:bg-sky-100/90',
    dotClass: 'bg-sky-500'
  },
  {
    status: 'PENDING_VERIFICATION',
    label: 'Por verificar',
    badgeClass: 'bg-orange-50 text-orange-700 border border-orange-200',
    calendarClass: 'bg-orange-50/95 border-orange-300 text-orange-950 border-l-[3px] border-l-orange-500 hover:bg-orange-100/90',
    dotClass: 'bg-orange-500'
  },
  {
    status: 'CONFIRMED',
    label: 'Confirmada por clienta',
    badgeClass: EMERALD_BADGE_CLASS,
    calendarClass: EMERALD_CALENDAR_CLASS,
    dotClass: 'bg-emerald-500'
  },
  {
    status: 'IN_PROGRESS',
    label: 'En atención',
    badgeClass: 'bg-cyan-50 text-cyan-700 border border-cyan-200',
    calendarClass: 'bg-cyan-50/95 border-cyan-300 text-cyan-950 border-l-[3px] border-l-cyan-500 hover:bg-cyan-100/90',
    dotClass: 'bg-cyan-500'
  },
  {
    status: 'COMPLETED',
    label: 'Completada',
    badgeClass: 'bg-purple-50 text-purple-700 border border-purple-200',
    calendarClass: 'bg-purple-50/95 border-purple-300 text-purple-950 border-l-[3px] border-l-purple-500 hover:bg-purple-100/90',
    dotClass: 'bg-purple-500'
  },
  {
    status: 'CANCELLED',
    label: 'Cancelada',
    badgeClass: 'bg-rose-50 text-rose-700 border border-rose-200',
    calendarClass: 'bg-rose-50/95 border-rose-300 text-rose-950 border-l-[3px] border-l-rose-500 hover:bg-rose-100/90',
    dotClass: 'bg-rose-500'
  },
  {
    status: 'NO_SHOW',
    label: 'Inasistencia',
    badgeClass: 'bg-slate-100 text-slate-700 border border-slate-300',
    calendarClass: 'bg-slate-100/95 border-slate-300 text-slate-800 border-l-[3px] border-l-slate-500 hover:bg-slate-200/90',
    dotClass: 'bg-slate-500'
  }
];

export function getAppointmentStatusPresentation(status: AppointmentStatus | string): AppointmentStatusPresentation | undefined {
  return APPOINTMENT_STATUS_PRESENTATIONS.find(presentation => presentation.status === status);
}

/**
 * Las citas agendadas (PENDING_CONFIRMATION / CONFIRMED) se muestran en AMARILLO hasta que la clienta
 * confirme su asistencia (attendance_confirmed_at != null), momento en el cual cambian a VERDE.
 * Los demás estados (Pendiente de abono, Por verificar, En atención, Completada, Cancelada, Inasistencia)
 * conservan su color propio diferenciado.
 */
export function getAppointmentStatusBadgeClass(
  status: AppointmentStatus | string,
  attendanceConfirmedAt?: string | null
): string {
  if (ATTENDANCE_COLOR_STATUSES.has(status)) {
    return attendanceConfirmedAt ? EMERALD_BADGE_CLASS : AMBER_BADGE_CLASS;
  }
  return getAppointmentStatusPresentation(status)?.badgeClass || 'bg-slate-100 text-slate-700 border border-slate-200';
}

export function getAppointmentStatusCalendarClass(
  status: AppointmentStatus | string,
  attendanceConfirmedAt?: string | null
): string {
  if (ATTENDANCE_COLOR_STATUSES.has(status)) {
    return attendanceConfirmedAt ? EMERALD_CALENDAR_CLASS : AMBER_CALENDAR_CLASS;
  }
  return getAppointmentStatusPresentation(status)?.calendarClass || 'bg-slate-100/95 border-slate-300 text-slate-700 border-l-[3px] border-l-slate-400 hover:bg-slate-200/90';
}

export function getAppointmentStatusLabel(status: AppointmentStatus | string): string {
  return getAppointmentStatusPresentation(status)?.label || status || 'Agendada';
}

export function getAppointmentStatusDotClass(
  status: AppointmentStatus | string,
  attendanceConfirmedAt?: string | null
): string {
  if (ATTENDANCE_COLOR_STATUSES.has(status)) {
    return attendanceConfirmedAt ? 'bg-emerald-500' : 'bg-amber-500';
  }
  return getAppointmentStatusPresentation(status)?.dotClass || 'bg-slate-400';
}
