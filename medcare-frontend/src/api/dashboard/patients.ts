import { cleanParams, getData, getWithMeta, postData, type RequestOptions } from '../http';
import type {
  CreatedId, CreatePatientRequest, PatientDetail, PatientListItem, PatientListMeta, PatientSearchParams,
} from '../types';

/** Sorted by last name, first name. May be served from a short server cache (≈1 min). */
export function listPatients(params?: PatientSearchParams, opts?: RequestOptions) {
  return getWithMeta<PatientListItem[], PatientListMeta>('/patients', cleanParams(params), opts);
}

/**
 * Errors:
 *  422 validation_failed → details e.g. "mrn is required.", "Invalid email format",
 *                          "Invalid phone format", "Invalid date of birth"
 *  409 create_failed     → usually a duplicate MRN in this clinic
 */
export function createPatient(body: CreatePatientRequest): Promise<CreatedId> {
  return postData<CreatedId>('/patients', body);
}

/** national_id is already masked by the server. 404 not_found = missing or another clinic. */
export function getPatient(id: number, opts?: RequestOptions): Promise<PatientDetail> {
  return getData<PatientDetail>(`/patients/${encodeURIComponent(String(id))}`, undefined, opts);
}
