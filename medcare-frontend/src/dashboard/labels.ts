import type { AppointmentStatus, InvoiceStatus, PatientStatus } from '../api/types';

export type Tone = 'success' | 'warning' | 'danger' | 'info' | 'muted';

/** "no_show" → "No show", "follow_up" → "Follow up" */
export function humanize(value: string): string {
  const text = value.replace(/_/g, ' ');
  return text.charAt(0).toUpperCase() + text.slice(1);
}

export function patientStatusTone(status: PatientStatus): Tone {
  switch (status) {
    case 'active': return 'success';
    case 'pending': return 'warning';
    default: return 'muted';
  }
}

export function appointmentStatusTone(status: AppointmentStatus): Tone {
  switch (status) {
    case 'completed': return 'success';
    case 'scheduled': return 'info';
    case 'no_show': return 'warning';
    case 'cancelled': return 'danger';
    default: return 'muted';
  }
}

export function invoiceStatusTone(status: InvoiceStatus): Tone {
  switch (status) {
    case 'paid': return 'success';
    case 'partial': return 'warning';
    case 'unpaid': return 'danger';
    default: return 'muted';
  }
}
