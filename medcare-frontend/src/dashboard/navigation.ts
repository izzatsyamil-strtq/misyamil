import CalendarDays from '@lucide/svelte/icons/calendar-days';
import ChartColumn from '@lucide/svelte/icons/chart-column';
import CircleAlert from '@lucide/svelte/icons/circle-exclamation-point';
import House from '@lucide/svelte/icons/house';
import Receipt from '@lucide/svelte/icons/receipt';
import Users from '@lucide/svelte/icons/users';
import navbar from './navbar.json';

/** Every Lucide icon component has this type */
export type IconComponent = typeof House;

export interface NavChild {
  label: string;
  path: string;
}

export interface NavItem {
  label: string;
  icon: IconComponent;
  /** leaf item (a link) */
  path?: string;
  /** sub items shown under the item */
  children?: NavChild[];
}

export interface NavSection {
  title: string;
  items: NavItem[];
}

interface RawNavItem {
  label: string;
  /** Key of ICONS below, e.g. "users" */
  icon: string;
  path?: string;
  children?: NavChild[];
}

interface RawNavFile {
  brand: { name: string };
  sections: { title: string; items: RawNavItem[] }[];
}

/**
 * Icon names used in navbar.json. To use a new icon: import it from '@lucide/svelte/icons/<name>'
 * and add it here under the same name.
 */
const ICONS: Record<string, IconComponent> = {
  'calendar-days': CalendarDays,
  'chart-column': ChartColumn,
  house: House,
  receipt: Receipt,
  users: Users,
};

const raw = navbar as RawNavFile;

export const APP_NAME = raw.brand.name;

/** Where a signed-in user lands, and where "/" and "/login" redirect to */
export const DEFAULT_ROUTE = '/dashboard';

export const NAV_SECTIONS: NavSection[] = raw.sections.map((section) => ({
  title: section.title,
  items: section.items.map((item) => ({
    label: item.label,
    icon: ICONS[item.icon] ?? CircleAlert,
    path: item.path,
    children: item.children,
  })),
}));
