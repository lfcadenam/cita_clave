import { AppointmentStatus } from './admin-appointment.models';

export interface AppointmentStatusPresentation {
  status: AppointmentStatus;
  label: string;
  badgeClass: string;
  calendarClass: string;
  dotClass: string;
}

export const APPOINTMENT_STATUS_PRESENTATIONS: AppointmentStatusPresentation[] = [
  {
    status: 'PENDING_CONFIRMATION',
    label: 'Pendiente de confirmación',
    badgeClass: 'bg-indigo-50 text-indigo-700 border border-indigo-200',
    calendarClass: 'bg-indigo-50/95 border-indigo-300 text-indigo-950 border-l-[3px] border-l-indigo-500 hover:bg-indigo-100/90',
    dotClass: 'bg-indigo-500'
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
    badgeClass: 'bg-amber-50 text-amber-700 border border-amber-200',
    calendarClass: 'bg-amber-50/95 border-amber-300 text-amber-950 border-l-[3px] border-l-amber-500 hover:bg-amber-100/90',
    dotClass: 'bg-amber-500'
  },
  {
    status: 'CONFIRMED',
    label: 'Confirmada',
    badgeClass: 'bg-emerald-50 text-emerald-700 border border-emerald-200',
    calendarClass: 'bg-emerald-50/95 border-emerald-300 text-emerald-950 border-l-[3px] border-l-emerald-500 hover:bg-emerald-100/90',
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

export function getAppointmentStatusBadgeClass(status: AppointmentStatus | string): string {
  return getAppointmentStatusPresentation(status)?.badgeClass || 'bg-slate-100 text-slate-700 border border-slate-200';
}

export function getAppointmentStatusCalendarClass(status: AppointmentStatus | string): string {
  return getAppointmentStatusPresentation(status)?.calendarClass || 'bg-slate-100/95 border-slate-300 text-slate-700 border-l-[3px] border-l-slate-400 hover:bg-slate-200/90';
}

export function getAppointmentStatusLabel(status: AppointmentStatus | string): string {
  return getAppointmentStatusPresentation(status)?.label || status || 'Agendada';
}
