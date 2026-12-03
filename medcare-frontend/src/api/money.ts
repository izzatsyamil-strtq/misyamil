import type { DateTimeString, MoneyString } from './types';

/** "120.50" → 12050. String-based, no float rounding errors. */
export function toCents(value: MoneyString): number {
  const [whole, frac = ''] = value.trim().split('.');
  const sign = whole.startsWith('-') ? -1 : 1;
  return sign * (Math.abs(parseInt(whole, 10) || 0) * 100 + parseInt((frac + '00').slice(0, 2), 10));
}

/** 12050 → "120.50" (the format the API accepts for amounts) */
export function centsToMoney(cents: number): MoneyString {
  const sign = cents < 0 ? '-' : '';
  const abs = Math.abs(Math.round(cents));
  return `${sign}${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`;
}

/** Remaining balance of an invoice, in cents */
export function remainingCents(inv: { total_due: MoneyString; amount_paid: MoneyString }): number {
  return toCents(inv.total_due) - toCents(inv.amount_paid);
}

/** Display: 98.1 → "98.10" (for preview-total numbers and new_paid) */
export function formatAmount(value: number | MoneyString): string {
  return typeof value === 'number' ? value.toFixed(2) : centsToMoney(toCents(value));
}

/** Server datetime is clinic local time (Asia/Singapore, UTC+8, no DST) without an offset. */
export function parseClinicDateTime(value: DateTimeString): Date {
  return new Date(value.replace(' ', 'T') + '+08:00');
}

/** Token expiry (Unix SECONDS) → Date */
export function fromUnixSeconds(seconds: number): Date {
  return new Date(seconds * 1000);
}
