import { parseClinicDateTime, toCents } from '../api/money';
import type { DateTimeString, MoneyString } from '../api/types';

const integer = new Intl.NumberFormat('en-US');
const clinicDateTime = new Intl.DateTimeFormat('en-SG', {
  dateStyle: 'medium',
  timeStyle: 'short',
  timeZone: 'Asia/Singapore',
});

/** 13647 → "13,647" */
export function formatCount(value: number): string {
  return integer.format(value);
}

/** 12050 cents → "120.50", with thousands separators. Integer maths only. */
export function formatCents(cents: number): string {
  const sign = cents < 0 ? '-' : '';
  const abs = Math.abs(Math.round(cents));
  return `${sign}${integer.format(Math.floor(abs / 100))}.${String(abs % 100).padStart(2, '0')}`;
}

/** "1234.5" → "1,234.50" (the API sends money as strings) */
export function formatMoney(value: MoneyString): string {
  return formatCents(toCents(value));
}

/** "2026-12-10 09:30:00" (clinic time) → "Dec 10, 2026, 9:30 AM" */
export function formatClinicDateTime(value: DateTimeString | null): string {
  if (!value) return '—';
  return clinicDateTime.format(parseClinicDateTime(value));
}
