import { cleanParams, getData, getWithMeta, postData, type RequestOptions } from '../http';
import type {
  AppointmentListItem, AppointmentListMeta, AppointmentListParams, AppointmentSummary,
  CreateAppointmentRequest, CreatedId,
} from '../types';

/** Newest first. Doctors get only their own (meta.scope === 'doctor'). */
export function listAppointments(params?: AppointmentListParams, opts?: RequestOptions) {
  return getWithMeta<AppointmentListItem[], AppointmentListMeta>('/appointments', cleanParams(params), opts);
}

/**
 * 422 validation_failed, details can include:
 *  "Invalid patient.", "Invalid doctor.", "Invalid appointment date.", "Invalid visit type.",
 *  "Chief complaint must be valid text of 255 characters or fewer.", "Invalid consultation fee.",
 *  "Selected patient or doctor is not available for this clinic."
 * The server does NOT check double bookings.
 */
export function createAppointment(body: CreateAppointmentRequest): Promise<CreatedId> {
  return postData<CreatedId>('/appointments', body);
}

export function getAppointmentSummary(opts?: RequestOptions): Promise<AppointmentSummary> {
  return getData<AppointmentSummary>('/appointments/summary', undefined, opts);
}
