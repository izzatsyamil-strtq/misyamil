import { jwtDecode } from 'jwt-decode';
import type { JwtClaims } from './types';

/** Read claims WITHOUT verifying. For UI timing only, never for security decisions. */
export function readClaims(token: string): JwtClaims | null {
  try {
    return jwtDecode<JwtClaims>(token);
  } catch {
    return null;
  }
}

/** Local expiry in ms. Uses expires_in (server clock), so a wrong device clock does not matter. */
export function localExpiryMs(expiresIn: number): number {
  return Date.now() + expiresIn * 1000;
}

/** True when less than `marginSec` seconds remain (or expiry is unknown) → the token is treated as gone. */
export function isExpiringSoon(expiryMs: number | null, marginSec = 60): boolean {
  return expiryMs === null || Date.now() >= expiryMs - marginSec * 1000;
}
