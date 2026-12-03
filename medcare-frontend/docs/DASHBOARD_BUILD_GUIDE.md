# Analytics Dashboard — Complete Build Guide

**Stack:** Svelte 5 (runes) · Vite 8 · TypeScript 6 · Bun · ApexCharts · jsVectorMap · axios · JWT · RabbitMQ Web STOMP
**Backend:** PHP (REST + JWT), Redis (server side only), RabbitMQ (realtime push)
**Styling:** one global stylesheet, `src/app.css` (supplied separately — copy it in unchanged)

---

## 0. Instructions for the AI model reading this file

You are building a single-page admin dashboard. Everything you need is in this file. Follow these rules exactly:

1. **Create every file listed in section 5, with the exact content given in sections 6–8.** Copy code blocks verbatim. Do not "improve", shorten or restructure them.
2. **Do not install, add, remove or upgrade any package.** The packages are already installed with exact versions (section 2). Never run `npm install`, `bun add` or similar.
3. **Svelte 5 runes only.** Never use Svelte 4 syntax: no `export let`, no `$:`, no `on:click`, no `createEventDispatcher`, no `<slot>`, no `writable()` stores. Use `$props()`, `$state()`, `$derived()`, `$effect()`, `onclick={...}`, callback props.
4. **Any `.ts` file that uses runes (`$state`, `$derived`, `$effect`) must be named `*.svelte.ts`.** Import it with the `.svelte.js` extension (the official Svelte convention — TypeScript and Vite map it to the `.ts` file), for example `import { auth } from '$lib/auth/auth.svelte.js';`. Never import it as `'…/auth.svelte'` (the Svelte tooling treats that as a component) and never as `'…/auth.svelte.ts'`.
5. **No `<style>` blocks in components, no Tailwind, no Bootstrap, no inline colours.** Use only the class names from `src/app.css`. Do not rename classes.
6. **Never store the JWT in `localStorage`, `sessionStorage` or a JS-readable cookie.** The access token lives in memory only (`auth.svelte.ts`). The refresh token is an HttpOnly cookie set by PHP.
7. **The browser never connects to Redis or to RabbitMQ's AMQP port.** It only talks to PHP over HTTPS and to RabbitMQ through the Web STOMP WebSocket (`/ws`).
8. Use `import type { ... }` for type-only imports (the project uses `verbatimModuleSyntax`).
9. Work in the order of section 10.1, then run `bun run check` and fix every error before finishing.
10. When something is ambiguous, choose the option that matches the reference screenshot described in section 1.

---

## 1. What you are building

A light, clean analytics dashboard (dark mode supported) with a fixed left sidebar, a sticky top bar and a content area.

### 1.1 Layout at 1440 px wide (desktop)

```
┌────────────┬──────────────────────────────────────────────────────────────────────────────┐
│ [logo] Name│ [🔍 Search...]                                  🌙  ⣿  🔔5  ⚙  ↺  (avatar•)    │ ← topbar 68px
│        [«] ├──────────────────────────────────────────────────────────────────────────────┤
│ GENERAL    │ Analytics                                              Dashboards › Analytics │ ← page title 66px
│ ⌂ Dashboards ^ ┌──────────────┐ ┌─────────────────────┬────────────────────────────────────┐ │
│   Analytics│ │[👁]  Page View│ │ Conversions          │ Performance        [ALL][1M][6M][1Y]│ │
│   Finance  │ │       13,647 │ │                      │ ┌────────────────────────────────┐ │ │
│   Sales    │ └──────────────┘ │     ╭─ ─ ─ ─╮        │ │ We regret to inform you that… │ │ │
│ APPS       │ ┌──────────────┐ │    ╱ striped ╲       │ └────────────────────────────────┘ │ │
│ 🛍 Ecommerce v│[↗]   Clicks  │ │   │  gauge    │      │  78 ┤        ▇           ▇         │ │
│ 💬 Chat     │ │        9,526 │ │    ╲ 65.2%  ╱        │     ┤  ▇  ▇  ▇  ▇  ▇  ▇  ▇  ▇  ▇  ▇  │ │
│ ✉ Email    │ └──────────────┘ │  Returning Customer  │     ┤  ▇ ~▇~~▇~ ▇  ▇ ~▇~~▇~ ▇ ~▇~ ▇  │ │
│ 📅 Calendar v┌──────────────┐ │                      │   0 ┼──┴──┴──┴──┴──┴──┴──┴──┴──┴──  │ │
│ ☑ Todo     │ │[↗]Conversions│ │ This Week  Last Week │     Jan Feb … Dec                  │ │
│ ☺ Social   │ │        65.2% │ │  23.5k      41.05k   │        ● Page Views  ● Clicks      │ │
│ 👤 Contacts │ └──────────────┘ │ [   View Details   ] │                                    │ │
│ 🧾 Invoices v┌──────────────┐ └─────────────────────┴────────────────────────────────────┘ │
│ CUSTOM     │ │[👤] New Users│                                                            │
│ ▢ Pages   v│ │         9.5k │                                                            │
│            │ └──────────────┘                                                            │
│            │ ┌──────────────────────────────────────────────────────────────────────────┐ │
│            │ │ Sessions by Country                                         [View Data ▾]│ │
│            │ ├──────────────────────────────────────────────────────────────────────────┤ │
│            │ │  (world map, selected countries in purple)    🇺🇸 United States  6,590 · 38.2%│ │
│            │ │                                                ▓▓▓▓▓▓▓▓░░░░░░░░░░░░░░    │ │
│            │ └──────────────────────────────────────────────────────────────────────────┘ │
└────────────┴──────────────────────────────────────────────────────────────────────────────┘
```

### 1.2 Exact content and colours

| Element | Spec |
|---|---|
| Page background | `#f8f8fa` (token `--body-bg`) |
| Cards, sidebar, topbar | white, 1px border `#ebedf1`, radius 8px, very soft shadow |
| Primary purple (bars, gauge) | `#7958d3` |
| Green (Clicks line/area) | `#5ec269` |
| Headings / big numbers | `#333b5b`, Hanken Grotesk, weight 600 |
| Secondary text | `#617084` |
| Sidebar width / topbar height | 256px / 68px |
| Gap between cards | 22px |
| Stat cards (left column, top→bottom) | **Page View** `13,647` (blue eye icon on light-blue square) · **Clicks** `9,526` (green "open in new" icon) · **Conversions** `65.2%` (red trending-up icon) · **New Users** `9.5k` (yellow user-circle icon). Icon square 56px, label and value right-aligned. |
| Conversions panel | Radial gauge from −135° to +135°, striped (dashed) purple bar, light grey track, value `65.2%` and label `Returning Customer` inside the bottom opening. Below: `This Week 23.5k` and `Last Week 41.05k`. Full-width light grey button **View Details**. |
| Performance panel | Title + period buttons `ALL 1M 6M 1Y` (1Y active = grey fill). Teal one-line alert (text cut with "…"). Mixed chart: purple columns "Page Views" + green smooth area "Clicks", dashed horizontal grid lines, legend at the bottom with round markers. |
| 1Y mock data | Page Views `[34, 65, 46, 68, 49, 61, 42, 44, 78, 52, 63, 67]` · Clicks `[8, 12, 7, 17, 21, 11, 5, 9, 7, 29, 12, 35]` · Jan–Dec |
| Sessions by Country | Card header with **View Data ▾** dropdown. Body: world map (left 7/12) + list of countries with flag, sessions, percent and a progress bar (right 5/12). |
| Topbar right icons | moon (theme), grid (apps), bell with red badge (unread count), settings, history, round avatar with a small status dot (green = realtime connected). |
| Sidebar | Sections GENERAL / APPS / CUSTOM. "Dashboards" is expanded (light purple gradient background, blue house icon, chevron pointing up), children Analytics (active, dark text), Finance, Sales. |

> The brand is a placeholder: a gradient square with three white bars plus the text from `VITE_APP_NAME`. Do not copy any third-party logo.

---

## 2. Tech stack and pinned versions (do not change)

Verified against the npm registry on 2026-12-03. These are the newest stable releases, past every published security advisory.

| Package | Version | Why it is here |
|---|---|---|
| `svelte` | 5.60.0 | UI framework (runes) |
| `vite` | 8.4.1 | Dev server + bundler (patched for all 2026 dev-server advisories) |
| `@sveltejs/vite-plugin-svelte` | 7.3.2 | Svelte support for Vite 8 |
| `typescript` | 6.0.3 | Type checking. **Not 7.x** — `svelte-check` supports TypeScript 5–6 only |
| `svelte-check` | 4.7.9 | `bun run check` |
| `@tsconfig/svelte` | 5.0.9 | Base tsconfig |
| `@types/node` | 26.6.11 | Types for `vite.config.ts` |
| `axios` | 1.21.1 | HTTP client to PHP, JWT interceptors (≥1.20.0 fixes the 2026 advisories) |
| `jwt-decode` | 4.0.0 | Read `exp` from the JWT in the browser (no verification — PHP verifies) |
| `@stomp/stompjs` | 7.5.0 | RabbitMQ Web STOMP client over WebSocket (realtime) |
| `apexcharts` | 8.9.1 | Radial gauge + mixed bar/area chart |
| `jsvectormap` | 1.7.0 | World map |
| `@lucide/svelte` | 1.86.0 | Icons (per-icon imports) |
| `flag-icons` | 7.6.0 | Country flags (CSS) |
| `@fontsource-variable/hanken-grotesk` | 5.3.0 | Self-hosted font (no Google Fonts request) |

**Not used on purpose:** `redis`, `ioredis` (Node-only, and Redis must never be exposed to browsers), `amqplib` (Node-only, browsers cannot open AMQP TCP sockets), `jsonwebtoken`/`jose` (verifying or signing tokens is the backend's job).

Runtime: Bun 1.3 or newer for installing and running scripts (`bun audit` needs it). Vite 8 needs Node `^20.19.0 || >=22.12.0` (or start it with `bun --bun run dev`).

---

## 3. Architecture — how the browser talks to the PHP backend

```
                        HTTPS (same origin)                         private network
 ┌──────────────┐   /api/*  JSON + Authorization: Bearer <JWT>   ┌──────────────┐      ┌───────┐
 │              │ ─────────────────────────────────────────────▶ │  PHP API     │ ───▶ │ Redis │
 │  Svelte SPA  │ ◀───────────── JSON ─────────────────────────── │  (JWT issue/ │      └───────┘
 │  (browser)   │   /api/auth/refresh  uses HttpOnly cookie      │   verify)    │
 │              │                                                └──────┬───────┘
 │              │   WSS /ws  STOMP frames                               │ publish JSON events
 │              │ ◀──────────────────────────────────────────┐          ▼
 └──────────────┘   CONNECT login=<userId> passcode=<JWT>    │   ┌──────────────┐
                                                            └── │  RabbitMQ    │
                                                                │  Web STOMP   │
                                                                │  :15674/ws   │
                                                                └──────────────┘
```

* **REST + JWT.** Every API call goes through `src/lib/api/http.ts` (axios). A request interceptor adds `Authorization: Bearer <access token>`. If the token expires within 30 s it is refreshed first. On a `401`, the client refreshes once and retries the request once.
* **Token storage.** The access token (short-lived, ~15 min) is kept in memory only. The refresh token is an `HttpOnly; Secure; SameSite=Strict` cookie scoped to `/api/auth`, so JavaScript can never read it. On page reload, the app calls `POST /api/auth/refresh` to get a new access token silently.
* **One refresh at a time.** Parallel 401s share a single refresh request. A timer refreshes 60 s before expiry. Tabs stay in sync with `BroadcastChannel` (logout in one tab logs out all tabs).
* **Realtime.** The browser opens one WebSocket to RabbitMQ's Web STOMP plugin and subscribes to a topic exchange. PHP publishes JSON events (new totals, notifications, announcements). The UI updates instantly. The JWT is sent as the STOMP passcode; RabbitMQ asks PHP to validate it (section 9.4).
* **Redis.** Used by PHP only: refresh-token store, JWT deny-list on logout, login rate limiting, cache of dashboard aggregates. The frontend has no Redis code at all.
* **Mock mode.** With `VITE_USE_MOCK=true` the app uses an in-browser fake backend (`src/lib/mock.ts`): any email/password logs in, data is static, and fake realtime events arrive every few seconds. This lets you build and check the UI before the PHP API exists. It must be `false` in production.

---

## 4. Project setup

The project was created and the packages installed with Bun by the user (exact versions from section 2). In the project folder:

1. Delete the demo files from the scaffold: `src/lib/Counter.svelte`, `src/assets/svelte.svg`, `public/vite.svg`.
2. Replace `src/app.css` with the supplied `app.css` file (unchanged).
3. Create or overwrite every file in section 5 with the content from sections 6–8.
4. Copy `.env.example` to `.env` (keep `VITE_USE_MOCK=true` until the PHP API is ready).

Scripts:

| Command | What it does |
|---|---|
| `bun run dev` | Start the dev server on http://localhost:5173 (proxies `/api` and `/ws`) |
| `bun run check` | Type-check everything (must report 0 errors) |
| `bun run build` | Production build into `dist/` |
| `bun run preview` | Serve the production build locally |
| `bun audit` | Check installed packages against known vulnerabilities |

---

## 5. File tree

```
my-dashboard/
├── .env.example
├── .env.production
├── index.html
├── package.json
├── svelte.config.js
├── tsconfig.json
├── tsconfig.app.json
├── tsconfig.node.json
├── vite.config.ts
├── public/
│   └── favicon.svg
└── src/
    ├── app.css                         ← supplied file, do not edit
    ├── main.ts
    ├── App.svelte
    ├── vite-env.d.ts
    ├── lib/
    │   ├── config.ts
    │   ├── types.ts
    │   ├── format.ts
    │   ├── charts.ts
    │   ├── navigation.ts
    │   ├── mock.ts
    │   ├── actions/
    │   │   └── clickOutside.ts
    │   ├── api/
    │   │   ├── errors.ts
    │   │   ├── http.ts
    │   │   └── dashboard.ts
    │   ├── auth/
    │   │   └── auth.svelte.ts
    │   ├── realtime/
    │   │   └── realtime.svelte.ts
    │   └── stores/
    │       ├── router.svelte.ts
    │       ├── theme.svelte.ts
    │       └── ui.svelte.ts
    ├── components/
    │   ├── layout/
    │   │   ├── BrandLogo.svelte
    │   │   ├── PageTitle.svelte
    │   │   ├── Sidebar.svelte
    │   │   └── Topbar.svelte
    │   ├── ui/
    │   │   └── Alert.svelte
    │   └── dashboard/
    │       ├── StatCard.svelte
    │       ├── ConversionsPanel.svelte
    │       ├── PerformancePanel.svelte
    │       └── SessionsByCountry.svelte
    └── pages/
        ├── Analytics.svelte
        ├── ComingSoon.svelte
        └── Login.svelte
```

---

## 6. Configuration files

### `package.json`

Keep the dependency versions that Bun wrote. The file must look like this (only `name` may differ):

```json
{
  "name": "my-dashboard",
  "private": true,
  "version": "0.0.0",
  "type": "module",
  "scripts": {
    "dev": "vite",
    "build": "vite build",
    "preview": "vite preview",
    "check": "svelte-check --tsconfig ./tsconfig.app.json && tsc -p tsconfig.node.json"
  },
  "dependencies": {
    "@fontsource-variable/hanken-grotesk": "5.3.0",
    "@lucide/svelte": "1.86.0",
    "@stomp/stompjs": "7.5.0",
    "apexcharts": "8.9.1",
    "axios": "1.21.1",
    "flag-icons": "7.6.0",
    "jsvectormap": "1.7.0",
    "jwt-decode": "4.0.0"
  },
  "devDependencies": {
    "@sveltejs/vite-plugin-svelte": "7.3.2",
    "@tsconfig/svelte": "5.0.9",
    "@types/node": "26.6.11",
    "svelte": "5.60.0",
    "svelte-check": "4.7.9",
    "typescript": "6.0.3",
    "vite": "8.4.1"
  }
}
```

### `vite.config.ts`

```ts
import { fileURLToPath, URL } from 'node:url';
import { svelte } from '@sveltejs/vite-plugin-svelte';
import { defineConfig, loadEnv } from 'vite';

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  // The '' prefix also loads non-VITE_ keys. They are used here only and are never sent to the browser.
  const env = loadEnv(mode, process.cwd(), '');
  const apiTarget = env.DEV_PROXY_API_TARGET || 'http://localhost:8000';
  const wsTarget = env.DEV_PROXY_WS_TARGET || 'http://localhost:15674';

  return {
    plugins: [svelte()],
    resolve: {
      alias: {
        $lib: fileURLToPath(new URL('./src/lib', import.meta.url)),
      },
    },
    server: {
      host: 'localhost',
      port: 5173,
      strictPort: true,
      proxy: {
        // PHP API. If your PHP routes do NOT start with /api, add:
        // rewrite: (path) => path.replace(/^\/api/, ''),
        '/api': { target: apiTarget, changeOrigin: true },
        // RabbitMQ Web STOMP (plugin default: ws://localhost:15674/ws)
        '/ws': { target: wsTarget, changeOrigin: true, ws: true },
      },
    },
    preview: {
      host: 'localhost',
      port: 4173,
    },
    build: {
      target: 'es2022',
      sourcemap: false,
    },
  };
});
```

### `svelte.config.js`

```js
import { vitePreprocess } from '@sveltejs/vite-plugin-svelte';

/** @type {import('@sveltejs/vite-plugin-svelte').SvelteConfig} */
export default {
  preprocess: vitePreprocess(),
};
```

### `tsconfig.json`

```json
{
  "files": [],
  "references": [{ "path": "./tsconfig.app.json" }, { "path": "./tsconfig.node.json" }]
}
```

### `tsconfig.app.json`

```json
{
  "extends": "@tsconfig/svelte/tsconfig.json",
  "compilerOptions": {
    "tsBuildInfoFile": "./node_modules/.tmp/tsconfig.app.tsbuildinfo",
    "target": "ES2022",
    "lib": ["ES2022", "DOM", "DOM.Iterable"],
    "module": "ESNext",
    "moduleResolution": "bundler",
    "types": ["vite/client"],
    "useDefineForClassFields": true,
    "strict": true,
    "noEmit": true,
    "allowJs": true,
    "checkJs": true,
    "isolatedModules": true,
    "verbatimModuleSyntax": true,
    "moduleDetection": "force",
    "skipLibCheck": true,
    "noUnusedLocals": true,
    "noUnusedParameters": true,
    "noFallthroughCasesInSwitch": true,
    "paths": {
      "$lib": ["./src/lib"],
      "$lib/*": ["./src/lib/*"]
    }
  },
  "include": ["src/**/*.ts", "src/**/*.js", "src/**/*.svelte"]
}
```

### `tsconfig.node.json`

```json
{
  "compilerOptions": {
    "tsBuildInfoFile": "./node_modules/.tmp/tsconfig.node.tsbuildinfo",
    "target": "ES2023",
    "lib": ["ES2023"],
    "module": "ESNext",
    "moduleResolution": "bundler",
    "types": ["node"],
    "skipLibCheck": true,
    "verbatimModuleSyntax": true,
    "moduleDetection": "force",
    "noEmit": true,
    "strict": true,
    "noUnusedLocals": true,
    "noUnusedParameters": true
  },
  "include": ["vite.config.ts"]
}
```

### `index.html`

No inline scripts (keeps a strict Content-Security-Policy possible).

```html
<!doctype html>
<html lang="en" data-theme="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="color-scheme" content="light dark" />
    <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
    <title>Analytics Dashboard</title>
  </head>
  <body>
    <div id="app"></div>
    <script type="module" src="/src/main.ts"></script>
  </body>
</html>
```

### `public/favicon.svg`

```svg
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">
  <defs>
    <linearGradient id="g" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="#356bf6"/>
      <stop offset="1" stop-color="#7958d3"/>
    </linearGradient>
  </defs>
  <rect width="32" height="32" rx="8" fill="url(#g)"/>
  <rect x="8" y="17" width="4" height="7" rx="1.5" fill="#fff"/>
  <rect x="14" y="12" width="4" height="12" rx="1.5" fill="#fff"/>
  <rect x="20" y="8" width="4" height="16" rx="1.5" fill="#fff"/>
</svg>
```

### `.env.example`

Copy this file to `.env` for local development.

```bash
# Name shown next to the logo
VITE_APP_NAME=YourBrand

# REST API base path. Relative = same origin (through the Vite proxy in dev, nginx in prod)
VITE_API_BASE_URL=/api

# RabbitMQ Web STOMP endpoint. Leave empty to use ws(s)://<current host>/ws
VITE_STOMP_URL=
VITE_STOMP_EXCHANGE=dashboard.events
VITE_STOMP_VHOST=/

# true = fake login + fake data + fake realtime (no backend needed). MUST be false in production.
VITE_USE_MOCK=true

# Dev-server proxy targets (read by vite.config.ts only, never shipped to the browser)
DEV_PROXY_API_TARGET=http://localhost:8000
DEV_PROXY_WS_TARGET=http://localhost:15674
```

### `.env.production`

Vite loads this on `bun run build` and it overrides `.env`.

```bash
VITE_USE_MOCK=false
```

---

## 7. Source code — `src/` root and `src/lib`

### `src/vite-env.d.ts`

```ts
/// <reference types="svelte" />
/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_APP_NAME?: string;
  readonly VITE_API_BASE_URL?: string;
  readonly VITE_STOMP_URL?: string;
  readonly VITE_STOMP_EXCHANGE?: string;
  readonly VITE_STOMP_VHOST?: string;
  readonly VITE_USE_MOCK?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}

// jsvectormap ships no TypeScript types
declare module 'jsvectormap';
declare module 'jsvectormap/dist/maps/world.js';
```

### `src/main.ts`

```ts
// Third-party CSS first, our stylesheet last so it can override them
import '@fontsource-variable/hanken-grotesk';
import 'flag-icons/css/flag-icons.min.css';
import 'jsvectormap/dist/jsvectormap.css';
import './app.css';

import { mount } from 'svelte';
import App from './App.svelte';
import { initTheme } from '$lib/stores/theme.svelte.js';

// Apply the saved/system theme before the first render
initTheme();

const target = document.getElementById('app');
if (!target) throw new Error('Missing <div id="app"> in index.html');

export default mount(App, { target });
```

### `src/lib/config.ts`

```ts
/** Runtime configuration from Vite env variables (see .env.example). */

function readBool(value: string | undefined, fallback: boolean): boolean {
  if (value === undefined || value === '') return fallback;
  return value === 'true' || value === '1';
}

function defaultStompUrl(): string {
  const protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
  return `${protocol}//${window.location.host}/ws`;
}

const env = import.meta.env;

export const config = {
  appName: env.VITE_APP_NAME || 'YourBrand',
  apiBaseUrl: env.VITE_API_BASE_URL || '/api',
  stompUrl: env.VITE_STOMP_URL || defaultStompUrl(),
  stompExchange: env.VITE_STOMP_EXCHANGE || 'dashboard.events',
  stompVhost: env.VITE_STOMP_VHOST || '/',
  useMock: readBool(env.VITE_USE_MOCK, false),
  requestTimeoutMs: 15_000,
} as const;

if (import.meta.env.PROD && config.useMock) {
  console.warn('[config] VITE_USE_MOCK is true in a production build — the dashboard shows fake data.');
}
```

### `src/lib/types.ts`

All JSON from PHP uses `snake_case` keys exactly as below.

```ts
export interface User {
  id: number | string;
  name: string;
  email: string;
  avatar_url: string | null;
  role: string;
}

/** Body of POST /auth/login and POST /auth/refresh */
export interface AuthResponse {
  access_token: string;
  token_type: 'Bearer';
  /** seconds until the access token expires */
  expires_in: number;
  user: User;
}

/** Claims we read from the access token (the browser never verifies it) */
export interface JwtClaims {
  sub: string;
  exp: number;
  iat: number;
  jti?: string;
  role?: string;
  [claim: string]: unknown;
}

export interface AnalyticsSummary {
  page_views: number;
  clicks: number;
  /** percent, e.g. 65.2 */
  conversion_rate: number;
  new_users: number;
}

export interface ConversionsData {
  /** percent, e.g. 65.2 */
  returning_customer_rate: number;
  this_week: number;
  last_week: number;
}

export type PerformanceRange = 'ALL' | '1M' | '6M' | '1Y';

export interface PerformanceData {
  range: PerformanceRange;
  categories: string[];
  page_views: number[];
  clicks: number[];
}

export type SessionsPeriod = 'this_month' | 'last_month' | 'this_year';

export interface CountrySession {
  /** ISO 3166-1 alpha-2, e.g. "US" */
  code: string;
  name: string;
  sessions: number;
  /** share of all sessions, 0–100 */
  percent: number;
}

export type AlertLevel = 'info' | 'success' | 'warning' | 'danger';

export interface Announcement {
  id: string;
  level: AlertLevel;
  message: string;
}

export interface NotificationItem {
  id: string;
  title: string;
  body: string;
  /** ISO 8601 date-time */
  created_at: string;
  read: boolean;
}

export interface NotificationsResponse {
  items: NotificationItem[];
  unread_count: number;
}

/** Every realtime message published by PHP to RabbitMQ has this shape */
export interface RealtimeEnvelope<T = unknown> {
  type: string;
  data: T;
  /** ISO 8601 date-time */
  ts: string;
}

export interface Crumb {
  label: string;
  href?: string;
}
```

### `src/lib/api/errors.ts`

```ts
import axios from 'axios';

/** Normalised error thrown by every API call. PHP error body: { "message": "...", "errors": { "field": ["..."] } } */
export class ApiError extends Error {
  readonly status: number;
  readonly errors: Record<string, string[]>;

  constructor(message: string, status = 0, errors: Record<string, string[]> = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.errors = errors;
  }
}

/** True when a request was cancelled with an AbortController (component unmounted, filter changed…) */
export function isCanceled(error: unknown): boolean {
  return axios.isCancel(error) || (error instanceof DOMException && error.name === 'AbortError');
}

export function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) return error;

  if (axios.isAxiosError(error)) {
    const status = error.response?.status ?? 0;
    const body = error.response?.data as { message?: unknown; errors?: unknown } | undefined;
    const message =
      typeof body?.message === 'string' && body.message !== ''
        ? body.message
        : status === 0
          ? 'Network error — please check your connection.'
          : `Request failed (${status}).`;
    const errors =
      body && typeof body.errors === 'object' && body.errors !== null
        ? (body.errors as Record<string, string[]>)
        : {};
    return new ApiError(message, status, errors);
  }

  return new ApiError(error instanceof Error ? error.message : 'Unexpected error.', 0);
}
```

### `src/lib/format.ts`

```ts
const numberFormat = new Intl.NumberFormat('en-US');
const compactFormat = new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 2 });
const relativeFormat = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

/** 13647 → "13,647" */
export function formatNumber(value: number): string {
  return numberFormat.format(value);
}

/** 9500 → "9.5k", 41050 → "41.05k" */
export function formatCompact(value: number): string {
  return compactFormat.format(value).toLowerCase();
}

/** 65.2 → "65.2%" */
export function formatPercent(value: number, digits = 1): string {
  return `${value.toFixed(digits)}%`;
}

const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
  ['year', 31_536_000],
  ['month', 2_592_000],
  ['week', 604_800],
  ['day', 86_400],
  ['hour', 3_600],
  ['minute', 60],
  ['second', 1],
];

/** ISO date → "5 minutes ago" */
export function timeAgo(iso: string): string {
  const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
  if (Number.isNaN(seconds)) return '';
  for (const [unit, size] of UNITS) {
    if (Math.abs(seconds) >= size || unit === 'second') {
      return relativeFormat.format(Math.round(seconds / size), unit);
    }
  }
  return '';
}
```

### `src/lib/charts.ts`

```ts
/** Colours for ApexCharts / jsVectorMap, read from the CSS tokens in app.css so they follow the theme. */
export interface ChartColors {
  primary: string;
  success: string;
  grid: string;
  label: string;
  heading: string;
  text: string;
  track: string;
  mapRegion: string;
  fontFamily: string;
  mode: 'light' | 'dark';
}

function cssVar(name: string, fallback: string): string {
  const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return value || fallback;
}

export function readChartColors(): ChartColors {
  return {
    primary: cssVar('--chart-series-1', '#7958d3'),
    success: cssVar('--chart-series-2', '#5ec269'),
    grid: cssVar('--chart-grid', '#ebedf1'),
    label: cssVar('--chart-label', '#8486a4'),
    heading: cssVar('--heading', '#333b5b'),
    text: cssVar('--text-secondary', '#617084'),
    track: cssVar('--surface-muted', '#eff2f6'),
    mapRegion: cssVar('--map-region', '#dee2e8'),
    fontFamily: cssVar('--font-sans', 'sans-serif'),
    mode: document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light',
  };
}
```

### `src/lib/navigation.ts`

```ts
import Calendar from '@lucide/svelte/icons/calendar';
import CircleUserRound from '@lucide/svelte/icons/circle-user-round';
import Files from '@lucide/svelte/icons/files';
import House from '@lucide/svelte/icons/house';
import ListTodo from '@lucide/svelte/icons/list-todo';
import Mail from '@lucide/svelte/icons/mail';
import MessageCircleMore from '@lucide/svelte/icons/message-circle-more';
import ReceiptText from '@lucide/svelte/icons/receipt-text';
import ShoppingBag from '@lucide/svelte/icons/shopping-bag';
import Smile from '@lucide/svelte/icons/smile';

/** Every Lucide icon component has this type */
export type IconComponent = typeof House;

export interface NavChild {
  label: string;
  path: string;
}

export interface NavItem {
  label: string;
  icon: IconComponent;
  /** leaf item */
  path?: string;
  /** parent item (expandable) */
  children?: NavChild[];
}

export interface NavSection {
  title: string;
  items: NavItem[];
}

export interface NavEntry {
  label: string;
  path: string;
  parent?: string;
  section: string;
}

export const NAV: NavSection[] = [
  {
    title: 'General',
    items: [
      {
        label: 'Dashboards',
        icon: House,
        children: [
          { label: 'Analytics', path: '/dashboards/analytics' },
          { label: 'Finance', path: '/dashboards/finance' },
          { label: 'Sales', path: '/dashboards/sales' },
        ],
      },
    ],
  },
  {
    title: 'Apps',
    items: [
      {
        label: 'Ecommerce',
        icon: ShoppingBag,
        children: [
          { label: 'Products', path: '/apps/ecommerce/products' },
          { label: 'Orders', path: '/apps/ecommerce/orders' },
          { label: 'Customers', path: '/apps/ecommerce/customers' },
        ],
      },
      { label: 'Chat', icon: MessageCircleMore, path: '/apps/chat' },
      { label: 'Email', icon: Mail, path: '/apps/email' },
      {
        label: 'Calendar',
        icon: Calendar,
        children: [
          { label: 'Schedule', path: '/apps/calendar/schedule' },
          { label: 'Integration', path: '/apps/calendar/integration' },
        ],
      },
      { label: 'Todo', icon: ListTodo, path: '/apps/todo' },
      { label: 'Social', icon: Smile, path: '/apps/social' },
      { label: 'Contacts', icon: CircleUserRound, path: '/apps/contacts' },
      {
        label: 'Invoices',
        icon: ReceiptText,
        children: [
          { label: 'Invoice List', path: '/apps/invoices' },
          { label: 'Invoice Details', path: '/apps/invoices/details' },
        ],
      },
    ],
  },
  {
    title: 'Custom',
    items: [
      {
        label: 'Pages',
        icon: Files,
        children: [
          { label: 'Profile', path: '/pages/profile' },
          { label: 'Settings', path: '/pages/settings' },
          { label: 'Activity', path: '/pages/activity' },
        ],
      },
    ],
  },
];

export function flattenNav(): NavEntry[] {
  const entries: NavEntry[] = [];
  for (const section of NAV) {
    for (const item of section.items) {
      if (item.path) entries.push({ label: item.label, path: item.path, section: section.title });
      for (const child of item.children ?? []) {
        entries.push({ label: child.label, path: child.path, parent: item.label, section: section.title });
      }
    }
  }
  return entries;
}

export function findNavEntry(path: string): NavEntry | null {
  return flattenNav().find((entry) => entry.path === path) ?? null;
}

/** Used by the topbar search box: jump to the first page whose name matches */
export function searchNav(query: string): NavEntry | null {
  const q = query.trim().toLowerCase();
  if (!q) return null;
  const entries = flattenNav();
  return (
    entries.find((entry) => entry.label.toLowerCase().startsWith(q)) ??
    entries.find(
      (entry) => entry.label.toLowerCase().includes(q) || (entry.parent ?? '').toLowerCase().includes(q),
    ) ??
    null
  );
}
```

### `src/lib/actions/clickOutside.ts`

```ts
import type { Action } from 'svelte/action';

/**
 * use:clickOutside={callback}
 * Calls `callback` when the user presses outside the element, or presses Escape.
 */
export const clickOutside: Action<HTMLElement, () => void> = (node, callback) => {
  let handler = callback;

  function onPointerDown(event: PointerEvent): void {
    if (event.target instanceof Node && !node.contains(event.target)) handler();
  }

  function onKeyDown(event: KeyboardEvent): void {
    if (event.key === 'Escape') handler();
  }

  document.addEventListener('pointerdown', onPointerDown, true);
  document.addEventListener('keydown', onKeyDown);

  return {
    update(next) {
      handler = next;
    },
    destroy() {
      document.removeEventListener('pointerdown', onPointerDown, true);
      document.removeEventListener('keydown', onKeyDown);
    },
  };
};
```

### `src/lib/mock.ts`

```ts
/**
 * In-browser fake backend, used only when VITE_USE_MOCK=true.
 * Lets you build and test the UI before the PHP API is ready.
 */
import { ApiError } from '$lib/api/errors';
import type {
  AnalyticsSummary,
  Announcement,
  AuthResponse,
  ConversionsData,
  CountrySession,
  NotificationItem,
  NotificationsResponse,
  PerformanceData,
  PerformanceRange,
  RealtimeEnvelope,
  SessionsPeriod,
  User,
} from '$lib/types';

const SESSION_KEY = 'mock-session-user';
const TOKEN_TTL_SECONDS = 15 * 60;

const MOCK_USER: User = {
  id: 1,
  name: 'Alex Morgan',
  email: 'admin@example.com',
  avatar_url: null,
  role: 'admin',
};

function delay(ms = 350): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function randomInt(min: number, max: number): number {
  return Math.floor(Math.random() * (max - min + 1)) + min;
}

function randomId(): string {
  return Math.random().toString(36).slice(2, 10);
}

function base64UrlJson(value: object): string {
  const bytes = new TextEncoder().encode(JSON.stringify(value));
  let binary = '';
  bytes.forEach((byte) => {
    binary += String.fromCharCode(byte);
  });
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Unsigned fake JWT: only jwt-decode reads it in mock mode */
function makeMockToken(user: User): string {
  const now = Math.floor(Date.now() / 1000);
  const header = base64UrlJson({ alg: 'none', typ: 'JWT' });
  const payload = base64UrlJson({
    sub: String(user.id),
    role: user.role,
    iat: now,
    exp: now + TOKEN_TTL_SECONDS,
    jti: randomId(),
  });
  return `${header}.${payload}.mock`;
}

function session(user: User): AuthResponse {
  return { access_token: makeMockToken(user), token_type: 'Bearer', expires_in: TOKEN_TTL_SECONDS, user };
}

export const mockAuth = {
  async login(email: string, password: string): Promise<AuthResponse> {
    await delay(500);
    if (!email || !password) throw new ApiError('Email and password are required.', 422);
    const user: User = { ...MOCK_USER, email };
    // Simulates the HttpOnly refresh cookie so a page reload keeps you logged in
    sessionStorage.setItem(SESSION_KEY, JSON.stringify(user));
    return session(user);
  },

  async refresh(): Promise<AuthResponse> {
    await delay(200);
    const stored = sessionStorage.getItem(SESSION_KEY);
    if (!stored) throw new ApiError('Not authenticated.', 401);
    return session(JSON.parse(stored) as User);
  },

  async logout(): Promise<void> {
    await delay(100);
    sessionStorage.removeItem(SESSION_KEY);
  },
};

// ---------------------------------------------------------------------------
// Data
// ---------------------------------------------------------------------------
const summary: AnalyticsSummary = { page_views: 13_647, clicks: 9_526, conversion_rate: 65.2, new_users: 9_500 };

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const YEAR_PAGE_VIEWS = [34, 65, 46, 68, 49, 61, 42, 44, 78, 52, 63, 67];
const YEAR_CLICKS = [8, 12, 7, 17, 21, 11, 5, 9, 7, 29, 12, 35];

function performanceFor(range: PerformanceRange): PerformanceData {
  switch (range) {
    case '6M':
      return {
        range,
        categories: MONTHS.slice(6),
        page_views: YEAR_PAGE_VIEWS.slice(6),
        clicks: YEAR_CLICKS.slice(6),
      };
    case '1M': {
      const days = Array.from({ length: 30 }, (_, index) => index);
      return {
        range,
        categories: days.map((index) => String(index + 1)),
        page_views: days.map((index) => 30 + Math.round(30 * Math.abs(Math.sin(index * 0.6)))),
        clicks: days.map((index) => 5 + Math.round(15 * Math.abs(Math.cos(index * 0.45)))),
      };
    }
    case 'ALL':
      return {
        range,
        categories: ['2019', '2020', '2021', '2022', '2023', '2024', '2025', '2026'],
        page_views: [212, 268, 331, 389, 446, 512, 590, 669],
        clicks: [41, 55, 72, 90, 104, 121, 150, 173],
      };
    case '1Y':
    default:
      return { range: '1Y', categories: [...MONTHS], page_views: [...YEAR_PAGE_VIEWS], clicks: [...YEAR_CLICKS] };
  }
}

const SESSIONS: Record<SessionsPeriod, CountrySession[]> = {
  this_month: [
    { code: 'US', name: 'United States', sessions: 6_590, percent: 38.2 },
    { code: 'RU', name: 'Russia', sessions: 3_880, percent: 22.5 },
    { code: 'CN', name: 'China', sessions: 2_830, percent: 16.4 },
    { code: 'CA', name: 'Canada', sessions: 2_170, percent: 12.6 },
    { code: 'BR', name: 'Brazil', sessions: 1_780, percent: 10.3 },
  ],
  last_month: [
    { code: 'US', name: 'United States', sessions: 5_910, percent: 35.9 },
    { code: 'IN', name: 'India', sessions: 3_620, percent: 22.0 },
    { code: 'DE', name: 'Germany', sessions: 2_750, percent: 16.7 },
    { code: 'GB', name: 'United Kingdom', sessions: 2_310, percent: 14.0 },
    { code: 'AU', name: 'Australia', sessions: 1_860, percent: 11.4 },
  ],
  this_year: [
    { code: 'US', name: 'United States', sessions: 71_240, percent: 34.8 },
    { code: 'CN', name: 'China', sessions: 45_120, percent: 22.0 },
    { code: 'IN', name: 'India', sessions: 36_900, percent: 18.0 },
    { code: 'BR', name: 'Brazil', sessions: 27_400, percent: 13.4 },
    { code: 'MY', name: 'Malaysia', sessions: 24_210, percent: 11.8 },
  ],
};

const NOTIFICATION_SAMPLES: [string, string][] = [
  ['New order received', 'Order #10482 was placed for $249.00.'],
  ['Server load is high', 'API response time is above 800 ms.'],
  ['New user signed up', 'A new customer created an account.'],
  ['Weekly report ready', 'Your analytics summary for last week is available.'],
  ['Payment received', 'Invoice INV-2093 has been paid.'],
];

function makeNotification(read: boolean, minutesAgo = 0): NotificationItem {
  const [title, body] = NOTIFICATION_SAMPLES[randomInt(0, NOTIFICATION_SAMPLES.length - 1)];
  return {
    id: randomId(),
    title,
    body,
    created_at: new Date(Date.now() - minutesAgo * 60_000).toISOString(),
    read,
  };
}

export const mockApi = {
  async summary(): Promise<AnalyticsSummary> {
    await delay();
    return { ...summary };
  },

  async conversions(): Promise<ConversionsData> {
    await delay();
    return { returning_customer_rate: 65.2, this_week: 23_500, last_week: 41_050 };
  },

  async performance(range: PerformanceRange): Promise<PerformanceData> {
    await delay(450);
    return performanceFor(range);
  },

  async sessionsByCountry(period: SessionsPeriod): Promise<CountrySession[]> {
    await delay(400);
    return SESSIONS[period].map((row) => ({ ...row }));
  },

  async announcement(): Promise<Announcement | null> {
    await delay(150);
    return {
      id: 'maintenance-2026-12',
      level: 'info',
      message:
        'We regret to inform you that our server is currently experiencing technical difficulties. Our team is working on a fix and expects normal service shortly.',
    };
  },

  async notifications(): Promise<NotificationsResponse> {
    await delay(300);
    const items = [3, 12, 45, 90, 180, 600, 1440].map((minutes, index) => makeNotification(index >= 5, minutes));
    return { items, unread_count: items.filter((item) => !item.read).length };
  },

  async markAllRead(): Promise<void> {
    await delay(100);
  },
};

/** Emits fake realtime events. Returns a stop function. */
export function startMockRealtime(emit: (envelope: RealtimeEnvelope) => void): () => void {
  const summaryTimer = setInterval(() => {
    summary.page_views += randomInt(3, 25);
    summary.clicks += randomInt(1, 12);
    summary.new_users += randomInt(0, 4);
    emit({ type: 'analytics.summary.updated', data: { ...summary }, ts: new Date().toISOString() });
  }, 8_000);

  const notificationTimer = setInterval(() => {
    emit({ type: 'notification.created', data: makeNotification(false), ts: new Date().toISOString() });
  }, 45_000);

  return () => {
    clearInterval(summaryTimer);
    clearInterval(notificationTimer);
  };
}
```

### `src/lib/auth/auth.svelte.ts`

```ts
/**
 * Authentication state and JWT lifecycle.
 * - Access token: memory only (never localStorage / sessionStorage).
 * - Refresh token: HttpOnly cookie set by PHP — JavaScript never sees it.
 * - Only one refresh request at a time; proactive refresh 60 s before expiry.
 * - Tabs stay in sync through BroadcastChannel.
 */
import axios from 'axios';
import { jwtDecode } from 'jwt-decode';
import { toApiError } from '$lib/api/errors';
import { config } from '$lib/config';
import { mockAuth } from '$lib/mock';
import type { AuthResponse, JwtClaims, User } from '$lib/types';

const REFRESH_MARGIN_MS = 60_000;
const MIN_VALIDITY_MS = 30_000;
const RETRY_AFTER_MS = 15_000;
const MAX_TIMER_MS = 2_147_000_000;

class AuthState {
  accessToken = $state<string | null>(null);
  user = $state<User | null>(null);
  /** true once the first silent refresh has finished (success or failure) */
  ready = $state(false);
  isAuthenticated = $derived(this.accessToken !== null && this.user !== null);
}

export const auth = new AuthState();

// Separate axios instance WITHOUT the auth interceptors, so refreshing can never loop
const authHttp = axios.create({
  baseURL: config.apiBaseUrl,
  timeout: config.requestTimeoutMs,
  withCredentials: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

const channel: BroadcastChannel | null =
  typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel('auth');

let refreshTimer: ReturnType<typeof setTimeout> | undefined;
let refreshInFlight: Promise<string | null> | null = null;

function msUntilExpiry(token: string): number {
  try {
    const { exp } = jwtDecode<JwtClaims>(token);
    return typeof exp === 'number' ? exp * 1000 - Date.now() : 0;
  } catch {
    return 0;
  }
}

function scheduleRefresh(token: string): void {
  clearTimeout(refreshTimer);
  const delay = Math.min(Math.max(msUntilExpiry(token) - REFRESH_MARGIN_MS, 5_000), MAX_TIMER_MS);
  refreshTimer = setTimeout(() => {
    void refreshAccessToken();
  }, delay);
}

function applySession(data: AuthResponse): void {
  auth.accessToken = data.access_token;
  auth.user = data.user;
  scheduleRefresh(data.access_token);
}

function clearSession(): void {
  clearTimeout(refreshTimer);
  auth.accessToken = null;
  auth.user = null;
}

export async function login(email: string, password: string, remember: boolean): Promise<void> {
  try {
    const data = config.useMock
      ? await mockAuth.login(email, password)
      : (await authHttp.post<AuthResponse>('/auth/login', { email, password, remember })).data;
    applySession(data);
    channel?.postMessage('login');
  } catch (error) {
    throw toApiError(error);
  }
}

/** Gets a new access token using the HttpOnly refresh cookie. Resolves to null when logged out. */
export function refreshAccessToken(): Promise<string | null> {
  if (!refreshInFlight) {
    const request: Promise<AuthResponse> = config.useMock
      ? mockAuth.refresh()
      : authHttp.post<AuthResponse>('/auth/refresh').then((response) => response.data);

    refreshInFlight = request
      .then((data) => {
        applySession(data);
        return data.access_token;
      })
      .catch((error: unknown) => {
        const status = toApiError(error).status;
        const current = auth.accessToken;
        const stillValid = current !== null && msUntilExpiry(current) > 0;
        if (status === 401 || status === 403 || !stillValid) {
          clearSession();
          return null;
        }
        // Temporary problem (network / 5xx): keep the current token and try again shortly
        clearTimeout(refreshTimer);
        refreshTimer = setTimeout(() => {
          void refreshAccessToken();
        }, RETRY_AFTER_MS);
        return current;
      })
      .finally(() => {
        refreshInFlight = null;
      });
  }
  return refreshInFlight;
}

/** Returns a token valid for at least 30 s, refreshing first if needed. */
export async function getValidAccessToken(): Promise<string | null> {
  const token = auth.accessToken;
  if (token && msUntilExpiry(token) > MIN_VALIDITY_MS) return token;
  return refreshAccessToken();
}

export async function logout(): Promise<void> {
  const token = auth.accessToken;
  try {
    if (config.useMock) {
      await mockAuth.logout();
    } else {
      await authHttp.post('/auth/logout', null, {
        headers: token ? { Authorization: `Bearer ${token}` } : {},
      });
    }
  } catch {
    // Ignore network errors: the local session is cleared anyway
  } finally {
    clearSession();
    channel?.postMessage('logout');
  }
}

/** Called once at startup: silently restores the session from the refresh cookie. */
export async function initAuth(): Promise<void> {
  await refreshAccessToken();
  auth.ready = true;
}

channel?.addEventListener('message', (event: MessageEvent) => {
  if (event.data === 'logout') clearSession();
  if (event.data === 'login' && !auth.accessToken) void refreshAccessToken();
});
```

### `src/lib/api/http.ts`

```ts
/** axios instance for every PHP API call (except login/refresh/logout, see auth.svelte.ts). */
import axios, { type InternalAxiosRequestConfig } from 'axios';
import { getValidAccessToken, refreshAccessToken } from '$lib/auth/auth.svelte.js';
import { config } from '$lib/config';
import { toApiError } from './errors';

type RetriableRequest = InternalAxiosRequestConfig & { _retry?: boolean };

export const http = axios.create({
  baseURL: config.apiBaseUrl,
  timeout: config.requestTimeoutMs,
  withCredentials: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

// Attach a fresh access token to every request
http.interceptors.request.use(async (request) => {
  const token = await getValidAccessToken();
  if (token) request.headers.set('Authorization', `Bearer ${token}`);
  return request;
});

// On 401: refresh once and retry once. Every other error becomes an ApiError.
http.interceptors.response.use(
  (response) => response,
  async (error: unknown) => {
    if (axios.isCancel(error)) throw error;

    if (axios.isAxiosError(error)) {
      const original = error.config as RetriableRequest | undefined;
      if (error.response?.status === 401 && original && !original._retry) {
        original._retry = true;
        const token = await refreshAccessToken();
        if (token) {
          original.headers.set('Authorization', `Bearer ${token}`);
          return http.request(original);
        }
        // Refresh failed: the session is cleared and App.svelte shows the login page
      }
    }

    throw toApiError(error);
  },
);
```

### `src/lib/api/dashboard.ts`

```ts
/** Typed endpoint functions. Components call these, never axios directly. */
import { config } from '$lib/config';
import { mockApi } from '$lib/mock';
import type {
  AnalyticsSummary,
  Announcement,
  ConversionsData,
  CountrySession,
  NotificationsResponse,
  PerformanceData,
  PerformanceRange,
  SessionsPeriod,
} from '$lib/types';
import { http } from './http';

export async function getAnalyticsSummary(signal?: AbortSignal): Promise<AnalyticsSummary> {
  if (config.useMock) return mockApi.summary();
  const { data } = await http.get<AnalyticsSummary>('/dashboard/analytics/summary', { signal });
  return data;
}

export async function getConversions(signal?: AbortSignal): Promise<ConversionsData> {
  if (config.useMock) return mockApi.conversions();
  const { data } = await http.get<ConversionsData>('/dashboard/analytics/conversions', { signal });
  return data;
}

export async function getPerformance(range: PerformanceRange, signal?: AbortSignal): Promise<PerformanceData> {
  if (config.useMock) return mockApi.performance(range);
  const { data } = await http.get<PerformanceData>('/dashboard/analytics/performance', {
    params: { range },
    signal,
  });
  return data;
}

export async function getSessionsByCountry(period: SessionsPeriod, signal?: AbortSignal): Promise<CountrySession[]> {
  if (config.useMock) return mockApi.sessionsByCountry(period);
  const { data } = await http.get<CountrySession[]>('/dashboard/analytics/sessions-by-country', {
    params: { period },
    signal,
  });
  return data;
}

/** Returns null when there is no announcement (PHP answers 204 No Content). */
export async function getAnnouncement(signal?: AbortSignal): Promise<Announcement | null> {
  if (config.useMock) return mockApi.announcement();
  const response = await http.get<Announcement | ''>('/system/announcement', { signal });
  return response.status === 204 || !response.data ? null : response.data;
}

export async function getNotifications(signal?: AbortSignal): Promise<NotificationsResponse> {
  if (config.useMock) return mockApi.notifications();
  const { data } = await http.get<NotificationsResponse>('/notifications', { params: { limit: 20 }, signal });
  return data;
}

export async function markAllNotificationsRead(): Promise<void> {
  if (config.useMock) return mockApi.markAllRead();
  await http.post('/notifications/read-all');
}
```

### `src/lib/realtime/realtime.svelte.ts`

```ts
/**
 * Realtime updates from PHP through RabbitMQ Web STOMP (WebSocket).
 * Subscribes to the topic exchange (default "dashboard.events"):
 *   analytics.#                  → dashboard totals, charts
 *   system.#                     → announcements
 *   notification.user.<userId>   → this user's notifications
 * Components listen with onRealtime('<event type>', handler).
 */
import { Client, type IMessage } from '@stomp/stompjs';
import { auth, getValidAccessToken } from '$lib/auth/auth.svelte.js';
import { config } from '$lib/config';
import { startMockRealtime } from '$lib/mock';
import type { RealtimeEnvelope } from '$lib/types';

export type RealtimeStatus = 'disconnected' | 'connecting' | 'connected';

type Handler = (data: unknown, envelope: RealtimeEnvelope) => void;

class RealtimeState {
  status = $state<RealtimeStatus>('disconnected');
}

export const realtimeState = new RealtimeState();

const handlers = new Map<string, Set<Handler>>();
let client: Client | null = null;
let stopMock: (() => void) | null = null;

function dispatch(envelope: RealtimeEnvelope): void {
  handlers.get(envelope.type)?.forEach((handler) => handler(envelope.data, envelope));
  handlers.get('*')?.forEach((handler) => handler(envelope.data, envelope));
}

function handleMessage(message: IMessage): void {
  try {
    const parsed: unknown = JSON.parse(message.body);
    if (parsed && typeof parsed === 'object' && typeof (parsed as RealtimeEnvelope).type === 'string') {
      dispatch(parsed as RealtimeEnvelope);
    }
  } catch (error) {
    console.warn('[realtime] ignored a message that is not valid JSON', error);
  }
}

/** Listen for one event type ("*" = all). Returns an unsubscribe function — call it on unmount. */
export function onRealtime<T>(type: string, handler: (data: T, envelope: RealtimeEnvelope<T>) => void): () => void {
  const set = handlers.get(type) ?? new Set<Handler>();
  handlers.set(type, set);
  const wrapped = handler as unknown as Handler;
  set.add(wrapped);
  return () => {
    set.delete(wrapped);
  };
}

export function startRealtime(): void {
  if (client || stopMock) return;

  if (config.useMock) {
    stopMock = startMockRealtime(dispatch);
    realtimeState.status = 'connected';
    return;
  }

  const exchange = config.stompExchange;
  const instance = new Client({
    brokerURL: config.stompUrl,
    reconnectDelay: 5_000,
    heartbeatIncoming: 10_000,
    heartbeatOutgoing: 10_000,
    connectionTimeout: 10_000,
    debug: import.meta.env.DEV ? (message: string) => console.debug('[stomp]', message) : () => {},

    // Runs before every (re)connect: always send a fresh JWT
    beforeConnect: async () => {
      realtimeState.status = 'connecting';
      const token = await getValidAccessToken();
      const user = auth.user;
      if (!token || !user) {
        realtimeState.status = 'disconnected';
        void instance.deactivate();
        return;
      }
      instance.connectHeaders = { login: String(user.id), passcode: token, host: config.stompVhost };
    },

    onConnect: () => {
      realtimeState.status = 'connected';
      instance.subscribe(`/exchange/${exchange}/analytics.#`, handleMessage);
      instance.subscribe(`/exchange/${exchange}/system.#`, handleMessage);
      const userId = auth.user?.id;
      if (userId !== undefined) {
        instance.subscribe(`/exchange/${exchange}/notification.user.${userId}`, handleMessage);
      }
    },

    onWebSocketClose: () => {
      // stompjs reconnects automatically while the client is active
      if (client) realtimeState.status = 'connecting';
    },

    onStompError: (frame) => {
      console.error('[realtime] broker error:', frame.headers['message'] ?? '', frame.body);
    },
  });

  client = instance;
  instance.activate();
}

export async function stopRealtime(): Promise<void> {
  if (stopMock) {
    stopMock();
    stopMock = null;
  }
  const instance = client;
  client = null;
  realtimeState.status = 'disconnected';
  if (instance) await instance.deactivate();
}
```

### `src/lib/stores/router.svelte.ts`

Hash-based router (`/#/dashboards/analytics`). No server rewrite rules needed.

```ts
export const DEFAULT_ROUTE = '/dashboards/analytics';

function readPath(): string {
  const raw = window.location.hash.slice(1); // drop the leading '#'
  const path = raw.split('?')[0] ?? '';
  return path.startsWith('/') ? path : '/';
}

class RouterState {
  path = $state(readPath());
}

export const router = new RouterState();

window.addEventListener('hashchange', () => {
  router.path = readPath();
});

/** navigate('/apps/chat'). replace=true does not add a browser history entry. */
export function navigate(path: string, replace = false): void {
  const target = `#${path}`;
  if (window.location.hash === target) return;
  if (replace) {
    history.replaceState(history.state, '', target);
    router.path = readPath();
  } else {
    window.location.hash = path;
  }
}
```

### `src/lib/stores/theme.svelte.ts`

```ts
export type ThemeMode = 'light' | 'dark';

const STORAGE_KEY = 'theme';

function readStored(): ThemeMode | null {
  try {
    const value = localStorage.getItem(STORAGE_KEY);
    return value === 'light' || value === 'dark' ? value : null;
  } catch {
    return null;
  }
}

function systemPrefersDark(): boolean {
  return window.matchMedia('(prefers-color-scheme: dark)').matches;
}

function apply(mode: ThemeMode): void {
  document.documentElement.setAttribute('data-theme', mode);
}

class ThemeState {
  mode = $state<ThemeMode>('light');
}

export const theme = new ThemeState();

export function initTheme(): void {
  theme.mode = readStored() ?? (systemPrefersDark() ? 'dark' : 'light');
  apply(theme.mode);
}

export function setTheme(mode: ThemeMode): void {
  theme.mode = mode;
  apply(mode);
  try {
    localStorage.setItem(STORAGE_KEY, mode);
  } catch {
    // storage blocked: the theme still applies for this visit
  }
}

export function toggleTheme(): void {
  setTheme(theme.mode === 'dark' ? 'light' : 'dark');
}
```

### `src/lib/stores/ui.svelte.ts`

```ts
const MOBILE_QUERY = '(max-width: 991.98px)';
const STORAGE_KEY = 'sidebar-collapsed';

function readCollapsed(): boolean {
  try {
    return localStorage.getItem(STORAGE_KEY) === '1';
  } catch {
    return false;
  }
}

function saveCollapsed(value: boolean): void {
  try {
    localStorage.setItem(STORAGE_KEY, value ? '1' : '0');
  } catch {
    // storage blocked: ignore
  }
}

class UiState {
  /** desktop: icon-only sidebar */
  sidebarCollapsed = $state(readCollapsed());
  /** below 992px: sidebar drawer open */
  mobileSidebarOpen = $state(false);
}

export const ui = new UiState();

export function isMobileViewport(): boolean {
  return window.matchMedia(MOBILE_QUERY).matches;
}

/** Sidebar toggle button: collapses on desktop, opens/closes the drawer on mobile */
export function toggleSidebar(): void {
  if (isMobileViewport()) {
    ui.mobileSidebarOpen = !ui.mobileSidebarOpen;
    return;
  }
  ui.sidebarCollapsed = !ui.sidebarCollapsed;
  saveCollapsed(ui.sidebarCollapsed);
}

export function expandSidebar(): void {
  ui.sidebarCollapsed = false;
  saveCollapsed(false);
}

export function closeMobileSidebar(): void {
  ui.mobileSidebarOpen = false;
}
```

---

## 8. Source code — components and pages

### `src/App.svelte`

```svelte
<script lang="ts">
  import { onMount, untrack } from 'svelte';
  import Sidebar from './components/layout/Sidebar.svelte';
  import Topbar from './components/layout/Topbar.svelte';
  import Analytics from './pages/Analytics.svelte';
  import ComingSoon from './pages/ComingSoon.svelte';
  import Login from './pages/Login.svelte';
  import { auth, initAuth } from '$lib/auth/auth.svelte.js';
  import { config } from '$lib/config';
  import { startRealtime, stopRealtime } from '$lib/realtime/realtime.svelte.js';
  import { DEFAULT_ROUTE, navigate, router } from '$lib/stores/router.svelte.js';
  import { closeMobileSidebar, ui } from '$lib/stores/ui.svelte.js';

  const year = new Date().getFullYear();

  onMount(() => {
    void initAuth();
  });

  // Route guard: logged-out users see /login, logged-in users never see /login
  $effect(() => {
    if (!auth.ready) return;
    const path = router.path;
    if (!auth.isAuthenticated) {
      if (path !== '/login') navigate('/login', true);
    } else if (path === '/login' || path === '/') {
      navigate(DEFAULT_ROUTE, true);
    }
  });

  // The realtime connection follows the login state
  $effect(() => {
    if (!auth.isAuthenticated) return;
    untrack(() => startRealtime());
    return () => {
      void stopRealtime();
    };
  });

  // Close the mobile drawer after every navigation
  $effect(() => {
    void router.path;
    untrack(() => closeMobileSidebar());
  });

  function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') closeMobileSidebar();
  }
</script>

<svelte:window onkeydown={onKeydown} />

{#if !auth.ready}
  <div class="app-loading">
    <span class="spinner" role="status" aria-label="Loading"></span>
  </div>
{:else if !auth.isAuthenticated}
  <Login />
{:else}
  <div
    class="app-layout"
    class:sidebar-collapsed={ui.sidebarCollapsed}
    class:sidebar-mobile-open={ui.mobileSidebarOpen}
  >
    <Sidebar />
    <button type="button" class="sidebar-backdrop" aria-label="Close menu" tabindex="-1" onclick={closeMobileSidebar}></button>

    <div class="app-main">
      <Topbar />
      <main class="page-content" id="main-content">
        {#if router.path === '/dashboards/analytics'}
          <Analytics />
        {:else}
          {#key router.path}
            <ComingSoon path={router.path} />
          {/key}
        {/if}
      </main>
      <footer class="footer">© {year} {config.appName}. All rights reserved.</footer>
    </div>
  </div>
{/if}
```

### `src/components/layout/BrandLogo.svelte`

```svelte
<script lang="ts">
  import { config } from '$lib/config';

  interface Props {
    showName?: boolean;
  }

  let { showName = true }: Props = $props();

  const uid = $props.id();
</script>

<span class="brand-logo">
  <svg class="brand-mark" viewBox="0 0 32 32" aria-hidden="true">
    <defs>
      <linearGradient id="brand-gradient-{uid}" x1="0" y1="0" x2="1" y2="1">
        <stop offset="0" stop-color="#356bf6" />
        <stop offset="1" stop-color="#7958d3" />
      </linearGradient>
    </defs>
    <rect width="32" height="32" rx="8" fill="url(#brand-gradient-{uid})" />
    <rect x="8" y="17" width="4" height="7" rx="1.5" fill="#fff" />
    <rect x="14" y="12" width="4" height="12" rx="1.5" fill="#fff" />
    <rect x="20" y="8" width="4" height="16" rx="1.5" fill="#fff" />
  </svg>
  {#if showName}
    <span class="brand-name">{config.appName}</span>
  {/if}
</span>
```

### `src/components/layout/Sidebar.svelte`

```svelte
<script lang="ts">
  import ChevronDown from '@lucide/svelte/icons/chevron-down';
  import SquareChevronLeft from '@lucide/svelte/icons/square-chevron-left';
  import BrandLogo from './BrandLogo.svelte';
  import { config } from '$lib/config';
  import { NAV, type NavItem } from '$lib/navigation';
  import { DEFAULT_ROUTE, router } from '$lib/stores/router.svelte.js';
  import { closeMobileSidebar, expandSidebar, toggleSidebar, ui } from '$lib/stores/ui.svelte.js';

  /** Which parent menus are expanded, keyed by label */
  let openMenus = $state<Record<string, boolean>>({});

  function isActive(item: NavItem): boolean {
    if (item.path) return router.path === item.path;
    return item.children?.some((child) => child.path === router.path) ?? false;
  }

  function onParentClick(label: string): void {
    if (ui.sidebarCollapsed) {
      expandSidebar();
      openMenus[label] = true;
      return;
    }
    openMenus[label] = !openMenus[label];
  }

  // Always expand the parent of the current page (also after search / deep links)
  $effect(() => {
    const path = router.path;
    for (const section of NAV) {
      for (const item of section.items) {
        if (item.children?.some((child) => child.path === path)) openMenus[item.label] = true;
      }
    }
  });
</script>

<aside class="sidebar" aria-label="Main navigation">
  <div class="sidebar-header">
    <a class="sidebar-brand" href={'#' + DEFAULT_ROUTE} aria-label="{config.appName} home">
      <BrandLogo />
    </a>
    <button type="button" class="sidebar-toggle" aria-label="Toggle sidebar" onclick={toggleSidebar}>
      <SquareChevronLeft size={22} strokeWidth={1.75} />
    </button>
  </div>

  <nav class="sidebar-body">
    {#each NAV as section (section.title)}
      <div class="menu-title">{section.title}</div>
      <ul class="menu">
        {#each section.items as item (item.label)}
          {@const Icon = item.icon}
          {@const active = isActive(item)}
          <li class="menu-item">
            {#if item.children}
              {@const open = openMenus[item.label] === true}
              <button
                type="button"
                class="menu-link"
                class:active
                class:is-open={open}
                aria-expanded={open}
                title={ui.sidebarCollapsed ? item.label : undefined}
                onclick={() => onParentClick(item.label)}
              >
                <span class="menu-icon"><Icon size={20} strokeWidth={1.75} /></span>
                <span class="menu-text">{item.label}</span>
                <span class="menu-arrow"><ChevronDown size={16} strokeWidth={2} /></span>
              </button>
              {#if open}
                <ul class="submenu">
                  {#each item.children as child (child.path)}
                    <li>
                      <a
                        class="submenu-link"
                        class:active={router.path === child.path}
                        href={'#' + child.path}
                        aria-current={router.path === child.path ? 'page' : undefined}
                        onclick={closeMobileSidebar}
                      >
                        {child.label}
                      </a>
                    </li>
                  {/each}
                </ul>
              {/if}
            {:else if item.path}
              <a
                class="menu-link"
                class:active
                href={'#' + item.path}
                aria-current={active ? 'page' : undefined}
                title={ui.sidebarCollapsed ? item.label : undefined}
                onclick={closeMobileSidebar}
              >
                <span class="menu-icon"><Icon size={20} strokeWidth={1.75} /></span>
                <span class="menu-text">{item.label}</span>
              </a>
            {/if}
          </li>
        {/each}
      </ul>
    {/each}
  </nav>
</aside>
```

### `src/components/layout/Topbar.svelte`

```svelte
<script lang="ts">
  import Bell from '@lucide/svelte/icons/bell';
  import Calendar from '@lucide/svelte/icons/calendar';
  import CircleUserRound from '@lucide/svelte/icons/circle-user-round';
  import Grip from '@lucide/svelte/icons/grip';
  import History from '@lucide/svelte/icons/history';
  import ListTodo from '@lucide/svelte/icons/list-todo';
  import LogOut from '@lucide/svelte/icons/log-out';
  import Mail from '@lucide/svelte/icons/mail';
  import Menu from '@lucide/svelte/icons/menu';
  import MessageCircleMore from '@lucide/svelte/icons/message-circle-more';
  import Moon from '@lucide/svelte/icons/moon';
  import ReceiptText from '@lucide/svelte/icons/receipt-text';
  import Search from '@lucide/svelte/icons/search';
  import Settings from '@lucide/svelte/icons/settings';
  import Sun from '@lucide/svelte/icons/sun';
  import User from '@lucide/svelte/icons/user';
  import { onMount } from 'svelte';
  import { clickOutside } from '$lib/actions/clickOutside';
  import { getNotifications, markAllNotificationsRead } from '$lib/api/dashboard';
  import { isCanceled } from '$lib/api/errors';
  import { auth, logout } from '$lib/auth/auth.svelte.js';
  import { timeAgo } from '$lib/format';
  import { searchNav } from '$lib/navigation';
  import { onRealtime, realtimeState } from '$lib/realtime/realtime.svelte.js';
  import { navigate } from '$lib/stores/router.svelte.js';
  import { theme, toggleTheme } from '$lib/stores/theme.svelte.js';
  import { toggleSidebar } from '$lib/stores/ui.svelte.js';
  import type { NotificationItem } from '$lib/types';

  type Panel = 'apps' | 'notifications' | 'user';

  const APPS = [
    { label: 'Chat', path: '/apps/chat', icon: MessageCircleMore },
    { label: 'Email', path: '/apps/email', icon: Mail },
    { label: 'Calendar', path: '/apps/calendar/schedule', icon: Calendar },
    { label: 'Todo', path: '/apps/todo', icon: ListTodo },
    { label: 'Contacts', path: '/apps/contacts', icon: CircleUserRound },
    { label: 'Invoices', path: '/apps/invoices', icon: ReceiptText },
  ];

  let openPanel = $state<Panel | null>(null);
  let query = $state('');
  let notifications = $state.raw<NotificationItem[]>([]);
  let unreadCount = $state(0);

  const initials = $derived(
    (auth.user?.name ?? '?')
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part.charAt(0).toUpperCase())
      .join(''),
  );

  function togglePanel(panel: Panel): void {
    openPanel = openPanel === panel ? null : panel;
    if (openPanel === 'notifications' && unreadCount > 0) void markRead();
  }

  /** Only closes the given panel, so clicking a different button does not fight with it */
  function closePanel(panel: Panel): void {
    if (openPanel === panel) openPanel = null;
  }

  async function markRead(): Promise<void> {
    unreadCount = 0;
    try {
      await markAllNotificationsRead();
    } catch (error) {
      console.warn('[notifications] could not mark as read', error);
    }
  }

  function onSearch(event: SubmitEvent): void {
    event.preventDefault();
    const match = searchNav(query);
    if (match) {
      navigate(match.path);
      query = '';
    }
  }

  function go(path: string): void {
    openPanel = null;
    navigate(path);
  }

  async function onLogout(): Promise<void> {
    openPanel = null;
    await logout();
    navigate('/login', true);
  }

  onMount(() => {
    const controller = new AbortController();
    getNotifications(controller.signal)
      .then((result) => {
        notifications = result.items;
        unreadCount = result.unread_count;
      })
      .catch((error: unknown) => {
        if (!isCanceled(error)) console.warn('[notifications] could not load', error);
      });

    const unsubscribe = onRealtime<NotificationItem>('notification.created', (item) => {
      notifications = [item, ...notifications].slice(0, 20);
      unreadCount += 1;
    });

    return () => {
      controller.abort();
      unsubscribe();
    };
  });
</script>

<header class="topbar">
  <div class="topbar-left">
    <button type="button" class="topbar-btn mobile-menu-btn" aria-label="Open menu" onclick={toggleSidebar}>
      <Menu size={22} strokeWidth={1.75} />
    </button>

    <form class="topbar-search" role="search" onsubmit={onSearch}>
      <Search class="topbar-search-icon" size={18} strokeWidth={2} />
      <input type="search" placeholder="Search..." aria-label="Search pages" autocomplete="off" bind:value={query} />
    </form>
  </div>

  <div class="topbar-right">
    <button
      type="button"
      class="topbar-btn"
      aria-label={theme.mode === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
      title="Toggle theme"
      onclick={toggleTheme}
    >
      {#if theme.mode === 'dark'}
        <Sun size={22} strokeWidth={1.75} />
      {:else}
        <Moon size={22} strokeWidth={1.75} />
      {/if}
    </button>

    <!-- Apps -->
    <div class="dropdown" use:clickOutside={() => closePanel('apps')}>
      <button
        type="button"
        class="topbar-btn"
        aria-label="Apps"
        aria-haspopup="true"
        aria-expanded={openPanel === 'apps'}
        onclick={() => togglePanel('apps')}
      >
        <Grip size={22} strokeWidth={1.75} />
      </button>
      {#if openPanel === 'apps'}
        <div class="dropdown-menu">
          <div class="apps-grid">
            {#each APPS as app (app.path)}
              {@const Icon = app.icon}
              <a class="apps-grid-item" href={'#' + app.path} onclick={() => (openPanel = null)}>
                <span class="apps-grid-icon"><Icon size={20} strokeWidth={1.75} /></span>
                {app.label}
              </a>
            {/each}
          </div>
        </div>
      {/if}
    </div>

    <!-- Notifications -->
    <div class="dropdown" use:clickOutside={() => closePanel('notifications')}>
      <button
        type="button"
        class="topbar-btn"
        aria-label={unreadCount > 0 ? `Notifications (${unreadCount} unread)` : 'Notifications'}
        aria-haspopup="true"
        aria-expanded={openPanel === 'notifications'}
        onclick={() => togglePanel('notifications')}
      >
        <Bell size={22} strokeWidth={1.75} />
        {#if unreadCount > 0}
          <span class="topbar-badge">{unreadCount > 99 ? '99+' : unreadCount}</span>
        {/if}
      </button>
      {#if openPanel === 'notifications'}
        <div class="dropdown-menu dropdown-menu-lg">
          <div class="dropdown-header"><span>Notifications</span></div>
          {#if notifications.length === 0}
            <p class="dropdown-empty">You're all caught up.</p>
          {:else}
            <ul class="notification-list">
              {#each notifications as item (item.id)}
                <li class="notification-item" class:is-unread={!item.read}>
                  <span class="notification-icon"><Bell size={16} /></span>
                  <div class="notification-content">
                    <p class="notification-title">{item.title}</p>
                    <p class="notification-body">{item.body}</p>
                    <p class="notification-time">{timeAgo(item.created_at)}</p>
                  </div>
                </li>
              {/each}
            </ul>
          {/if}
        </div>
      {/if}
    </div>

    <button type="button" class="topbar-btn hide-sm" aria-label="Settings" title="Settings" onclick={() => go('/pages/settings')}>
      <Settings size={22} strokeWidth={1.75} />
    </button>

    <button type="button" class="topbar-btn hide-sm" aria-label="Activity" title="Activity" onclick={() => go('/pages/activity')}>
      <History size={22} strokeWidth={1.75} />
    </button>

    <!-- User menu -->
    <div class="dropdown" use:clickOutside={() => closePanel('user')}>
      <button
        type="button"
        class="avatar-btn"
        aria-label="Account menu"
        aria-haspopup="true"
        aria-expanded={openPanel === 'user'}
        onclick={() => togglePanel('user')}
      >
        <span class="avatar-wrap">
          {#if auth.user?.avatar_url}
            <img class="avatar" src={auth.user.avatar_url} alt="" width="36" height="36" />
          {:else}
            <span class="avatar avatar-fallback">{initials}</span>
          {/if}
          <span class="avatar-status is-{realtimeState.status}" title="Live updates: {realtimeState.status}"></span>
        </span>
      </button>
      {#if openPanel === 'user'}
        <div class="dropdown-menu">
          <div class="dropdown-user">
            <p class="dropdown-user-name">{auth.user?.name}</p>
            <p class="dropdown-user-email">{auth.user?.email}</p>
          </div>
          <div class="dropdown-divider"></div>
          <button type="button" class="dropdown-item" onclick={() => go('/pages/profile')}>
            <User size={16} /> My profile
          </button>
          <button type="button" class="dropdown-item" onclick={() => go('/pages/settings')}>
            <Settings size={16} /> Settings
          </button>
          <div class="dropdown-divider"></div>
          <button type="button" class="dropdown-item text-danger" onclick={onLogout}>
            <LogOut size={16} /> Logout
          </button>
        </div>
      {/if}
    </div>
  </div>
</header>
```

### `src/components/layout/PageTitle.svelte`

```svelte
<script lang="ts">
  import ChevronRight from '@lucide/svelte/icons/chevron-right';
  import type { Crumb } from '$lib/types';

  interface Props {
    title: string;
    crumbs?: Crumb[];
  }

  let { title, crumbs = [] }: Props = $props();
</script>

<div class="page-title-box">
  <h1 class="page-title">{title}</h1>
  {#if crumbs.length > 0}
    <nav aria-label="Breadcrumb">
      <ol class="breadcrumb">
        {#each crumbs as crumb, index (crumb.label)}
          {@const last = index === crumbs.length - 1}
          <li class="breadcrumb-item" class:active={last}>
            {#if index > 0}
              <ChevronRight class="breadcrumb-sep" size={14} />
            {/if}
            {#if crumb.href && !last}
              <a href={crumb.href}>{crumb.label}</a>
            {:else}
              <span aria-current={last ? 'page' : undefined}>{crumb.label}</span>
            {/if}
          </li>
        {/each}
      </ol>
    </nav>
  {/if}
</div>
```

### `src/components/ui/Alert.svelte`

```svelte
<script lang="ts">
  import X from '@lucide/svelte/icons/x';
  import type { AlertLevel } from '$lib/types';

  interface Props {
    level?: AlertLevel;
    message: string;
    /** wrap = show the full text on several lines instead of one line with "…" */
    wrap?: boolean;
    onDismiss?: () => void;
  }

  let { level = 'info', message, wrap = false, onDismiss }: Props = $props();
</script>

<div class="alert alert-{level}" role={level === 'danger' ? 'alert' : 'status'}>
  <span class="alert-text" class:wrap title={wrap ? undefined : message}>{message}</span>
  {#if onDismiss}
    <button type="button" class="alert-close" aria-label="Dismiss" onclick={onDismiss}>
      <X size={16} />
    </button>
  {/if}
</div>
```

### `src/components/dashboard/StatCard.svelte`

```svelte
<script lang="ts">
  import type { IconComponent } from '$lib/navigation';

  type Variant = 'primary' | 'info' | 'success' | 'danger' | 'warning';

  interface Props {
    label: string;
    value: string;
    icon: IconComponent;
    variant?: Variant;
    loading?: boolean;
  }

  let { label, value, icon: Icon, variant = 'primary', loading = false }: Props = $props();

  // Briefly highlight the number when a realtime update changes it
  let flash = $state(false);
  let previous: string | undefined;

  $effect(() => {
    const current = value;
    if (previous !== undefined && previous !== current) {
      previous = current;
      flash = true;
      const timer = setTimeout(() => {
        flash = false;
      }, 1000);
      return () => clearTimeout(timer);
    }
    previous = current;
  });
</script>

<div class="card stat-card">
  <div class="stat-icon stat-icon--{variant}">
    <Icon size={28} strokeWidth={1.75} />
  </div>
  <div class="stat-content">
    <p class="stat-label">{label}</p>
    {#if loading}
      <span class="skeleton skeleton-value"></span>
    {:else}
      <p class="stat-value" class:is-updated={flash}>{value}</p>
    {/if}
  </div>
</div>
```

### `src/components/dashboard/ConversionsPanel.svelte`

Radial gauge. If the value/label sit slightly too high or low, adjust only `offsetY` (value: 40, name: 88).

```svelte
<script lang="ts">
  import ApexCharts from 'apexcharts';
  import { onMount } from 'svelte';
  import { readChartColors, type ChartColors } from '$lib/charts';
  import { formatCompact } from '$lib/format';
  import { theme } from '$lib/stores/theme.svelte.js';
  import type { ConversionsData } from '$lib/types';

  interface Props {
    data: ConversionsData | null;
    loading?: boolean;
    onViewDetails?: () => void;
  }

  let { data, loading = false, onViewDetails }: Props = $props();

  let chartEl = $state<HTMLDivElement>();
  let chart: ApexCharts | null = null;
  let ready = $state(false);

  function buildOptions(value: number, c: ChartColors): ApexCharts.ApexOptions {
    return {
      chart: {
        type: 'radialBar',
        height: 250,
        background: 'transparent',
        fontFamily: c.fontFamily,
      },
      series: [value],
      labels: ['Returning Customer'],
      colors: [c.primary],
      stroke: { dashArray: 4 }, // gives the striped look
      fill: { type: 'solid', opacity: 1 },
      plotOptions: {
        radialBar: {
          startAngle: -135,
          endAngle: 135,
          hollow: { size: '55%', background: 'transparent' },
          track: { background: c.track, strokeWidth: '100%', margin: 0 },
          dataLabels: {
            name: { show: true, offsetY: 88, fontSize: '15px', fontWeight: 600, color: c.heading },
            value: {
              show: true,
              offsetY: 40,
              fontSize: '21px',
              fontWeight: 600,
              color: c.heading,
              formatter: (val: number) => `${Number(val).toFixed(1)}%`,
            },
          },
        },
      },
      states: {
        hover: { filter: { type: 'none' } },
        active: { filter: { type: 'none' } },
      },
      theme: { mode: c.mode },
    };
  }

  onMount(() => {
    if (!chartEl) return;
    const instance = new ApexCharts(chartEl, buildOptions(data?.returning_customer_rate ?? 0, readChartColors()));
    chart = instance;
    void instance.render().then(() => {
      if (chart === instance) ready = true;
    });
    return () => {
      ready = false;
      chart = null;
      instance.destroy();
    };
  });

  // Keep the gauge in sync with the data and the theme
  $effect(() => {
    const value = data?.returning_customer_rate ?? 0;
    void theme.mode;
    if (!ready || !chart) return;
    void chart.updateOptions(buildOptions(value, readChartColors()), false, true);
  });
</script>

<section class="card-section">
  <div class="card-section-header">
    <h2 class="card-title">Conversions</h2>
  </div>

  <div class="conversions-chart" bind:this={chartEl} role="img" aria-label="Returning customer rate"></div>

  <div class="conversions-stats">
    <div class="conversions-stat">
      <p class="conversions-stat-label">This Week</p>
      {#if loading && !data}
        <span class="skeleton skeleton-text"></span>
      {:else}
        <p class="conversions-stat-value">{data ? formatCompact(data.this_week) : '—'}</p>
      {/if}
    </div>
    <div class="conversions-stat">
      <p class="conversions-stat-label">Last Week</p>
      {#if loading && !data}
        <span class="skeleton skeleton-text"></span>
      {:else}
        <p class="conversions-stat-value">{data ? formatCompact(data.last_week) : '—'}</p>
      {/if}
    </div>
  </div>

  <button type="button" class="btn btn-light btn-block" onclick={() => onViewDetails?.()}>View Details</button>
</section>
```

### `src/components/dashboard/PerformancePanel.svelte`

```svelte
<script lang="ts">
  import ApexCharts from 'apexcharts';
  import { onMount } from 'svelte';
  import Alert from '../ui/Alert.svelte';
  import { getPerformance } from '$lib/api/dashboard';
  import { isCanceled, toApiError } from '$lib/api/errors';
  import { readChartColors, type ChartColors } from '$lib/charts';
  import { onRealtime } from '$lib/realtime/realtime.svelte.js';
  import { theme } from '$lib/stores/theme.svelte.js';
  import type { Announcement, PerformanceData, PerformanceRange } from '$lib/types';

  interface Props {
    announcement: Announcement | null;
    onDismissAnnouncement?: () => void;
  }

  let { announcement, onDismissAnnouncement }: Props = $props();

  const RANGES: PerformanceRange[] = ['ALL', '1M', '6M', '1Y'];

  let range = $state<PerformanceRange>('1Y');
  let data = $state.raw<PerformanceData | null>(null);
  let loading = $state(true);
  let error = $state<string | null>(null);
  let reloadKey = $state(0);

  let chartEl = $state<HTMLDivElement>();
  let chart: ApexCharts | null = null;
  let ready = $state(false);

  function buildOptions(d: PerformanceData | null, c: ChartColors): ApexCharts.ApexOptions {
    return {
      chart: {
        type: 'line',
        height: 313,
        background: 'transparent',
        foreColor: c.label,
        fontFamily: c.fontFamily,
        parentHeightOffset: 0,
        toolbar: { show: false },
        zoom: { enabled: false },
      },
      series: [
        { name: 'Page Views', type: 'column', data: d?.page_views ?? [] },
        { name: 'Clicks', type: 'area', data: d?.clicks ?? [] },
      ],
      colors: [c.primary, c.success],
      stroke: { width: [0, 2], curve: 'smooth' },
      plotOptions: {
        bar: { columnWidth: '28%', borderRadius: 3, borderRadiusApplication: 'end' },
      },
      fill: {
        type: ['solid', 'gradient'],
        opacity: [1, 1],
        gradient: { type: 'vertical', shadeIntensity: 0, opacityFrom: 0.35, opacityTo: 0, stops: [0, 90, 100] },
      },
      dataLabels: { enabled: false },
      markers: { size: 0, hover: { size: 4 } },
      xaxis: {
        categories: d?.categories ?? [],
        axisBorder: { show: false },
        axisTicks: { show: false },
        tooltip: { enabled: false },
        labels: { style: { colors: c.label, fontSize: '12px' } },
      },
      yaxis: {
        min: 0,
        tickAmount: 10,
        labels: {
          style: { colors: c.label, fontSize: '12px' },
          formatter: (value: number) => String(Math.round(value)),
        },
      },
      grid: {
        borderColor: c.grid,
        strokeDashArray: 3,
        xaxis: { lines: { show: false } },
        yaxis: { lines: { show: true } },
        padding: { top: 0, right: 4, bottom: 0, left: 8 },
      },
      legend: {
        show: true,
        position: 'bottom',
        horizontalAlign: 'center',
        fontSize: '14px',
        fontWeight: 500,
        labels: { colors: c.text },
        markers: { size: 6, shape: 'circle', strokeWidth: 0 },
        itemMargin: { horizontal: 12, vertical: 0 },
        offsetY: 6,
      },
      tooltip: { shared: true, intersect: false, theme: c.mode },
      noData: { text: 'Loading…', style: { color: c.label, fontSize: '14px' } },
      theme: { mode: c.mode },
    };
  }

  // Load data whenever the range changes (or Retry is clicked)
  $effect(() => {
    const selected = range;
    void reloadKey;
    const controller = new AbortController();
    loading = true;
    error = null;
    getPerformance(selected, controller.signal)
      .then((result) => {
        data = result;
      })
      .catch((e: unknown) => {
        if (!isCanceled(e)) error = toApiError(e).message;
      })
      .finally(() => {
        if (!controller.signal.aborted) loading = false;
      });
    return () => controller.abort();
  });

  // Create the chart once
  onMount(() => {
    if (!chartEl) return;
    const instance = new ApexCharts(chartEl, buildOptions(data, readChartColors()));
    chart = instance;
    void instance.render().then(() => {
      if (chart === instance) ready = true;
    });
    return () => {
      ready = false;
      chart = null;
      instance.destroy();
    };
  });

  // Realtime: PHP can push fresh numbers for the range being viewed
  onMount(() =>
    onRealtime<PerformanceData>('analytics.performance.updated', (incoming) => {
      if (incoming.range === range) data = incoming;
    }),
  );

  // Keep the chart in sync with the data and the theme
  $effect(() => {
    const current = data;
    void theme.mode;
    if (!ready || !chart) return;
    void chart.updateOptions(buildOptions(current, readChartColors()), false, true);
  });
</script>

<section class="card-section">
  <div class="card-section-header">
    <h2 class="card-title">Performance</h2>
    <div class="period-tabs" role="group" aria-label="Time range">
      {#each RANGES as option (option)}
        <button
          type="button"
          class="period-btn"
          class:active={range === option}
          aria-pressed={range === option}
          disabled={loading && range === option}
          onclick={() => (range = option)}
        >
          {option}
        </button>
      {/each}
    </div>
  </div>

  {#if announcement}
    <Alert level={announcement.level} message={announcement.message} onDismiss={onDismissAnnouncement} />
  {/if}

  <div class="chart-box">
    <div bind:this={chartEl} role="img" aria-label="Page views and clicks over time"></div>
    {#if loading && !data}
      <div class="chart-overlay">
        <span class="spinner" role="status" aria-label="Loading chart"></span>
      </div>
    {:else if error}
      <div class="chart-overlay">
        <div class="state-inline">
          <p>{error}</p>
          <button type="button" class="btn btn-light btn-sm" onclick={() => reloadKey++}>Retry</button>
        </div>
      </div>
    {/if}
  </div>
</section>
```

### `src/components/dashboard/SessionsByCountry.svelte`

```svelte
<script lang="ts">
  import ChevronDown from '@lucide/svelte/icons/chevron-down';
  import { onMount } from 'svelte';
  import { clickOutside } from '$lib/actions/clickOutside';
  import { getSessionsByCountry } from '$lib/api/dashboard';
  import { isCanceled, toApiError } from '$lib/api/errors';
  import { readChartColors } from '$lib/charts';
  import { formatNumber } from '$lib/format';
  import { theme } from '$lib/stores/theme.svelte.js';
  import type { CountrySession, SessionsPeriod } from '$lib/types';

  // Minimal types for jsvectormap (the package ships none)
  interface MapTooltip {
    text: (content?: string, html?: boolean) => unknown;
  }
  interface VectorMap {
    destroy: () => void;
    updateSize?: () => void;
  }
  type VectorMapConstructor = new (options: Record<string, unknown>) => VectorMap;

  const MAP_ID = 'sessions-world-map';
  const PERIODS: { value: SessionsPeriod; label: string }[] = [
    { value: 'this_month', label: 'This Month' },
    { value: 'last_month', label: 'Last Month' },
    { value: 'this_year', label: 'This Year' },
  ];

  let period = $state<SessionsPeriod>('this_month');
  let menuOpen = $state(false);
  let countries = $state.raw<CountrySession[]>([]);
  let loading = $state(true);
  let error = $state<string | null>(null);
  let reloadKey = $state(0);

  let mapEl = $state<HTMLDivElement>();
  let mapLibraryReady = $state(false);
  let MapConstructor: VectorMapConstructor | null = null;
  let vectorMap: VectorMap | null = null;

  /**
   * world.js calls the GLOBAL jsVectorMap.addMap(), so the class must be on window
   * BEFORE the map file runs. Keep both imports dynamic — never make them static imports.
   */
  async function loadMapLibrary(): Promise<VectorMapConstructor> {
    const mod = await import('jsvectormap');
    const ctor = (mod.default ?? mod) as VectorMapConstructor;
    (window as unknown as Record<string, unknown>).jsVectorMap = ctor;
    await import('jsvectormap/dist/maps/world.js');
    return ctor;
  }

  function destroyMap(): void {
    if (vectorMap) {
      try {
        vectorMap.destroy();
      } catch {
        // the library can throw while tearing down; safe to ignore
      }
      vectorMap = null;
    }
    if (mapEl) mapEl.innerHTML = '';
  }

  function buildMap(rows: CountrySession[]): void {
    if (!MapConstructor || !mapEl) return;
    destroyMap();
    const colors = readChartColors();
    const byCode = new Map(rows.map((row) => [row.code.toUpperCase(), row]));
    vectorMap = new MapConstructor({
      selector: `#${MAP_ID}`,
      map: 'world',
      backgroundColor: 'transparent',
      draggable: false,
      zoomButtons: false,
      zoomOnScroll: false,
      regionsSelectable: false,
      selectedRegions: [...byCode.keys()],
      regionStyle: {
        initial: { fill: colors.mapRegion, fillOpacity: 1, stroke: 'none', strokeWidth: 0 },
        hover: { fillOpacity: 0.75, cursor: 'pointer' },
        selected: { fill: colors.primary },
        selectedHover: { fillOpacity: 0.85 },
      },
      onRegionTooltipShow: (_event: Event, tooltip: MapTooltip, code: string) => {
        const row = byCode.get(code);
        if (row) tooltip.text(`${row.name}: ${formatNumber(row.sessions)} sessions`);
      },
    });
  }

  function selectPeriod(value: SessionsPeriod): void {
    period = value;
    menuOpen = false;
  }

  onMount(() => {
    let cancelled = false;
    loadMapLibrary()
      .then((ctor) => {
        if (cancelled) return;
        MapConstructor = ctor;
        mapLibraryReady = true;
      })
      .catch((e: unknown) => console.error('[map] could not load jsVectorMap', e));

    // Redraw when the container width changes (sidebar collapse, window resize)
    const observer = new ResizeObserver(() => vectorMap?.updateSize?.());
    if (mapEl) observer.observe(mapEl);

    return () => {
      cancelled = true;
      observer.disconnect();
      destroyMap();
    };
  });

  // Load the country list whenever the period changes (or Retry is clicked)
  $effect(() => {
    const selected = period;
    void reloadKey;
    const controller = new AbortController();
    loading = true;
    error = null;
    getSessionsByCountry(selected, controller.signal)
      .then((rows) => {
        countries = rows;
      })
      .catch((e: unknown) => {
        if (!isCanceled(e)) error = toApiError(e).message;
      })
      .finally(() => {
        if (!controller.signal.aborted) loading = false;
      });
    return () => controller.abort();
  });

  // (Re)draw the map when the library is ready, the data changes or the theme changes
  $effect(() => {
    const rows = countries;
    void theme.mode;
    if (!mapLibraryReady) return;
    buildMap(rows);
  });
</script>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Sessions by Country</h2>
    <div class="dropdown" use:clickOutside={() => (menuOpen = false)}>
      <button
        type="button"
        class="btn btn-outline btn-sm"
        aria-haspopup="true"
        aria-expanded={menuOpen}
        onclick={() => (menuOpen = !menuOpen)}
      >
        View Data <ChevronDown size={16} />
      </button>
      {#if menuOpen}
        <div class="dropdown-menu">
          {#each PERIODS as option (option.value)}
            <button
              type="button"
              class="dropdown-item"
              class:is-active={option.value === period}
              onclick={() => selectPeriod(option.value)}
            >
              {option.label}
            </button>
          {/each}
        </div>
      {/if}
    </div>
  </div>

  <div class="card-body">
    <div class="sessions-grid">
      <div class="world-map" id={MAP_ID} bind:this={mapEl} role="img" aria-label="World map of sessions by country"></div>

      <div class="country-list">
        {#if loading && countries.length === 0}
          {#each [1, 2, 3, 4, 5] as placeholder (placeholder)}
            <span class="skeleton" style:height="34px"></span>
          {/each}
        {:else if error}
          <div class="state-inline">
            <p>{error}</p>
            <button type="button" class="btn btn-light btn-sm" onclick={() => reloadKey++}>Retry</button>
          </div>
        {:else if countries.length === 0}
          <p class="text-muted">No sessions recorded for this period.</p>
        {:else}
          {#each countries as country (country.code)}
            <div class="country-item">
              <span class="fi fi-{country.code.toLowerCase()} country-flag" aria-hidden="true"></span>
              <span class="country-name">{country.name}</span>
              <span class="country-value">{formatNumber(country.sessions)} · {country.percent.toFixed(1)}%</span>
              <div
                class="progress"
                role="progressbar"
                aria-label="{country.name} share of sessions"
                aria-valuenow={country.percent}
                aria-valuemin={0}
                aria-valuemax={100}
              >
                <div class="progress-bar" style:width="{Math.min(country.percent, 100)}%"></div>
              </div>
            </div>
          {/each}
        {/if}
      </div>
    </div>
  </div>
</div>
```

### `src/pages/Analytics.svelte`

```svelte
<script lang="ts">
  import CircleAlert from '@lucide/svelte/icons/circle-alert';
  import CircleUserRound from '@lucide/svelte/icons/circle-user-round';
  import Eye from '@lucide/svelte/icons/eye';
  import SquareArrowOutUpRight from '@lucide/svelte/icons/square-arrow-out-up-right';
  import TrendingUp from '@lucide/svelte/icons/trending-up';
  import { onMount } from 'svelte';
  import ConversionsPanel from '../components/dashboard/ConversionsPanel.svelte';
  import PerformancePanel from '../components/dashboard/PerformancePanel.svelte';
  import SessionsByCountry from '../components/dashboard/SessionsByCountry.svelte';
  import StatCard from '../components/dashboard/StatCard.svelte';
  import PageTitle from '../components/layout/PageTitle.svelte';
  import { getAnalyticsSummary, getAnnouncement, getConversions } from '$lib/api/dashboard';
  import { isCanceled, toApiError } from '$lib/api/errors';
  import { formatCompact, formatNumber, formatPercent } from '$lib/format';
  import { onRealtime } from '$lib/realtime/realtime.svelte.js';
  import { navigate } from '$lib/stores/router.svelte.js';
  import type { AnalyticsSummary, Announcement, ConversionsData } from '$lib/types';

  const DISMISSED_KEY = 'dismissed-announcement';

  let summary = $state.raw<AnalyticsSummary | null>(null);
  let conversions = $state.raw<ConversionsData | null>(null);
  let announcement = $state.raw<Announcement | null>(null);
  let loading = $state(true);
  let error = $state<string | null>(null);

  const firstLoad = $derived(loading && summary === null);

  function wasDismissed(id: string): boolean {
    try {
      return sessionStorage.getItem(DISMISSED_KEY) === id;
    } catch {
      return false;
    }
  }

  function showAnnouncement(next: Announcement | null): void {
    announcement = next && !wasDismissed(next.id) ? next : null;
  }

  function dismissAnnouncement(): void {
    if (announcement) {
      try {
        sessionStorage.setItem(DISMISSED_KEY, announcement.id);
      } catch {
        // storage blocked: the banner just hides for now
      }
    }
    announcement = null;
  }

  async function load(signal?: AbortSignal): Promise<void> {
    loading = true;
    error = null;
    try {
      const [summaryData, conversionsData, announcementData] = await Promise.all([
        getAnalyticsSummary(signal),
        getConversions(signal),
        getAnnouncement(signal).catch(() => null), // the banner is optional
      ]);
      summary = summaryData;
      conversions = conversionsData;
      showAnnouncement(announcementData);
    } catch (e) {
      if (!isCanceled(e)) error = toApiError(e).message;
    } finally {
      if (!signal?.aborted) loading = false;
    }
  }

  onMount(() => {
    const controller = new AbortController();
    void load(controller.signal);

    const unsubscribers = [
      onRealtime<AnalyticsSummary>('analytics.summary.updated', (data) => {
        summary = data;
      }),
      onRealtime<ConversionsData>('analytics.conversions.updated', (data) => {
        conversions = data;
      }),
      onRealtime<Announcement | null>('system.announcement', (data) => showAnnouncement(data)),
    ];

    return () => {
      controller.abort();
      unsubscribers.forEach((unsubscribe) => unsubscribe());
    };
  });
</script>

<PageTitle title="Analytics" crumbs={[{ label: 'Dashboards', href: '#/dashboards/analytics' }, { label: 'Analytics' }]} />

{#if error && summary === null}
  <div class="card">
    <div class="state-box">
      <span class="state-box-icon"><CircleAlert size={36} strokeWidth={1.5} /></span>
      <h2 class="state-box-title">Could not load the dashboard</h2>
      <p class="state-box-text">{error}</p>
      <button type="button" class="btn btn-primary" onclick={() => load()}>Try again</button>
    </div>
  </div>
{:else}
  <div class="dashboard-grid">
    <div class="stat-stack">
      <StatCard
        label="Page View"
        value={summary ? formatNumber(summary.page_views) : '—'}
        icon={Eye}
        variant="info"
        loading={firstLoad}
      />
      <StatCard
        label="Clicks"
        value={summary ? formatNumber(summary.clicks) : '—'}
        icon={SquareArrowOutUpRight}
        variant="success"
        loading={firstLoad}
      />
      <StatCard
        label="Conversions"
        value={summary ? formatPercent(summary.conversion_rate) : '—'}
        icon={TrendingUp}
        variant="danger"
        loading={firstLoad}
      />
      <StatCard
        label="New Users"
        value={summary ? formatCompact(summary.new_users) : '—'}
        icon={CircleUserRound}
        variant="warning"
        loading={firstLoad}
      />
    </div>

    <div class="card card-split">
      <ConversionsPanel data={conversions} loading={firstLoad} onViewDetails={() => navigate('/dashboards/sales')} />
      <PerformancePanel {announcement} onDismissAnnouncement={dismissAnnouncement} />
    </div>
  </div>

  <SessionsByCountry />
{/if}
```

### `src/pages/ComingSoon.svelte`

Placeholder for every menu entry that is not built yet.

```svelte
<script lang="ts">
  import Construction from '@lucide/svelte/icons/construction';
  import PageTitle from '../components/layout/PageTitle.svelte';
  import { findNavEntry } from '$lib/navigation';
  import { DEFAULT_ROUTE } from '$lib/stores/router.svelte.js';
  import type { Crumb } from '$lib/types';

  interface Props {
    path: string;
  }

  let { path }: Props = $props();

  const entry = $derived(findNavEntry(path));
  const crumbs = $derived<Crumb[]>(
    entry ? [{ label: entry.parent ?? entry.section }, { label: entry.label }] : [{ label: 'Not found' }],
  );
</script>

<PageTitle title={entry?.label ?? 'Page not found'} {crumbs} />

<div class="card">
  <div class="state-box">
    <span class="state-box-icon"><Construction size={36} strokeWidth={1.5} /></span>
    <h2 class="state-box-title">{entry ? `${entry.label} is coming soon` : 'We could not find that page'}</h2>
    <p class="state-box-text">
      {entry ? 'This screen is in the menu but has not been built yet.' : `There is no page at ${path}.`}
    </p>
    <a class="btn btn-primary" href={'#' + DEFAULT_ROUTE}>Back to Analytics</a>
  </div>
</div>
```

### `src/pages/Login.svelte`

```svelte
<script lang="ts">
  import Eye from '@lucide/svelte/icons/eye';
  import EyeOff from '@lucide/svelte/icons/eye-off';
  import BrandLogo from '../components/layout/BrandLogo.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import { toApiError } from '$lib/api/errors';
  import { login } from '$lib/auth/auth.svelte.js';
  import { config } from '$lib/config';
  import { DEFAULT_ROUTE, navigate } from '$lib/stores/router.svelte.js';

  let email = $state('');
  let password = $state('');
  let remember = $state(true);
  let showPassword = $state(false);
  let submitting = $state(false);
  let error = $state<string | null>(null);
  let fieldErrors = $state<Record<string, string[]>>({});

  const year = new Date().getFullYear();

  async function onSubmit(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (submitting) return;
    error = null;
    fieldErrors = {};

    if (!email.trim() || !password) {
      error = 'Please enter your email and password.';
      return;
    }

    submitting = true;
    try {
      await login(email.trim(), password, remember);
      navigate(DEFAULT_ROUTE, true);
    } catch (e) {
      const apiError = toApiError(e);
      if (apiError.status === 401) error = 'Invalid email or password.';
      else if (apiError.status === 429) error = 'Too many attempts. Please wait a few minutes and try again.';
      else error = apiError.message;
      fieldErrors = apiError.errors;
    } finally {
      submitting = false;
    }
  }
</script>

<div class="auth-page">
  <div class="card auth-card">
    <div class="auth-brand"><BrandLogo /></div>
    <h1 class="auth-title">Welcome back</h1>
    <p class="auth-subtitle">Sign in to continue to your dashboard.</p>

    {#if error}
      <Alert level="danger" message={error} wrap />
    {/if}

    <form onsubmit={onSubmit} novalidate>
      <div class="form-group">
        <label class="form-label" for="login-email">Email</label>
        <input
          id="login-email"
          class="form-control"
          class:is-invalid={!!fieldErrors.email}
          type="email"
          name="email"
          autocomplete="username"
          placeholder="you@company.com"
          required
          bind:value={email}
        />
        {#if fieldErrors.email}
          <span class="form-error">{fieldErrors.email[0]}</span>
        {/if}
      </div>

      <div class="form-group">
        <label class="form-label" for="login-password">Password</label>
        <div class="input-group">
          <input
            id="login-password"
            class="form-control"
            class:is-invalid={!!fieldErrors.password}
            type={showPassword ? 'text' : 'password'}
            name="password"
            autocomplete="current-password"
            placeholder="Enter your password"
            required
            bind:value={password}
          />
          <button
            type="button"
            class="input-action"
            aria-label={showPassword ? 'Hide password' : 'Show password'}
            onclick={() => (showPassword = !showPassword)}
          >
            {#if showPassword}
              <EyeOff size={18} />
            {:else}
              <Eye size={18} />
            {/if}
          </button>
        </div>
        {#if fieldErrors.password}
          <span class="form-error">{fieldErrors.password[0]}</span>
        {/if}
      </div>

      <div class="form-row">
        <label class="form-check">
          <input type="checkbox" bind:checked={remember} />
          Remember me
        </label>
      </div>

      <button type="submit" class="btn btn-primary btn-block" disabled={submitting}>
        {#if submitting}
          <span class="spinner spinner-sm spinner-light" aria-hidden="true"></span>
        {/if}
        {submitting ? 'Signing in…' : 'Sign in'}
      </button>
    </form>

    {#if config.useMock}
      <p class="demo-hint">Mock mode is on — any email and password will sign you in.</p>
    {/if}
    <p class="auth-footer">© {year} {config.appName}</p>
  </div>
</div>
```

---

## 9. Backend contract (give this section to the PHP developer)

The frontend works against this contract. With `VITE_USE_MOCK=true` none of it is needed; set it to `false` once PHP implements it.

### 9.1 General rules

* Base path `/api`, JSON in and out, UTF-8, `snake_case` keys (exactly as in `src/lib/types.ts`).
* Protected endpoints require `Authorization: Bearer <access JWT>`. Invalid or expired token → `401`.
* Error body for every 4xx/5xx: `{ "message": "Human readable text", "errors": { "field": ["Problem"] } }` (`errors` only for `422`).
* Recommended deployment: SPA, PHP and RabbitMQ behind **one origin** (nginx, section 9.6). Then no CORS is needed and `SameSite=Strict` cookies work.
* If the API must live on another origin: `Access-Control-Allow-Origin: https://dashboard.example.com` (exact origin, never `*`), `Access-Control-Allow-Credentials: true`, `Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With`, `Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS`, and the refresh cookie must use `SameSite=None; Secure`.

### 9.2 Authentication (JWT + refresh cookie)

| Method | Path | Request | Success response |
|---|---|---|---|
| POST | `/api/auth/login` | `{ "email": "...", "password": "...", "remember": true }` | `200` AuthResponse + `Set-Cookie: refresh_token=...` |
| POST | `/api/auth/refresh` | no body; browser sends the cookie | `200` AuthResponse + **rotated** cookie |
| POST | `/api/auth/logout` | optional `Authorization` header + cookie | `204`, cookie cleared |

AuthResponse:

```json
{
  "access_token": "<JWT>",
  "token_type": "Bearer",
  "expires_in": 900,
  "user": { "id": 42, "name": "Alex Morgan", "email": "alex@example.com", "avatar_url": null, "role": "admin" }
}
```

Requirements:

* **Access token:** JWT signed with RS256 or EdDSA (HS256 acceptable if the key never leaves PHP), lifetime 10–15 minutes. Claims: `sub` (user id as string), `iat`, `exp`, `jti` (unique id), `iss`, `aud`, optional `role`.
* **Refresh token:** long random opaque string (not a JWT), stored **hashed** in Redis. Cookie:
  `Set-Cookie: refresh_token=<value>; HttpOnly; Secure; SameSite=Strict; Path=/api/auth; Max-Age=1209600`
  (omit `Max-Age` when `remember` is false → session cookie).
* **Rotation:** every `/auth/refresh` issues a new refresh token and invalidates the old one. Keep the old one valid for ~30 seconds (grace window), because two tabs may refresh at the same moment. If an old token is reused after the grace window, revoke the whole token family (theft detection).
* **CSRF:** `/auth/refresh` and `/auth/logout` must reject requests without the header `X-Requested-With: XMLHttpRequest` (the frontend always sends it).
* **Login responses:** `401` wrong credentials, `422` validation errors, `429` too many attempts.
* **Logout:** delete the refresh token in Redis, put the access token's `jti` on a deny-list until its `exp`, clear the cookie (`Max-Age=0`, same `Path`).

### 9.3 Dashboard endpoints

| Method | Path | Query | Response |
|---|---|---|---|
| GET | `/api/dashboard/analytics/summary` | — | `{ "page_views": 13647, "clicks": 9526, "conversion_rate": 65.2, "new_users": 9500 }` |
| GET | `/api/dashboard/analytics/conversions` | — | `{ "returning_customer_rate": 65.2, "this_week": 23500, "last_week": 41050 }` |
| GET | `/api/dashboard/analytics/performance` | `range=ALL\|1M\|6M\|1Y` | `{ "range": "1Y", "categories": ["Jan", …, "Dec"], "page_views": [34, …], "clicks": [8, …] }` (all three arrays have the same length) |
| GET | `/api/dashboard/analytics/sessions-by-country` | `period=this_month\|last_month\|this_year` | `[ { "code": "US", "name": "United States", "sessions": 6590, "percent": 38.2 }, … ]` (top 5, ISO alpha-2 codes, percent of all sessions) |
| GET | `/api/system/announcement` | — | `{ "id": "maint-2026-12", "level": "info", "message": "…" }` or `204` when there is none. `level`: `info` (teal), `success`, `warning`, `danger` |
| GET | `/api/notifications` | `limit=20` | `{ "items": [ { "id": "n1", "title": "…", "body": "…", "created_at": "2026-12-03T02:15:00Z", "read": false } ], "unread_count": 5 }` |
| POST | `/api/notifications/read-all` | — | `204` |

### 9.4 RabbitMQ realtime (Web STOMP)

1. Enable plugins: `rabbitmq_web_stomp` and an auth backend (recommended: `rabbitmq_auth_backend_http`, so PHP validates the JWT).
2. Web STOMP listens on `:15674`, path `/ws` (defaults). The browser reaches it at `wss://<your-domain>/ws` through nginx (dev: Vite proxy).
3. Create a durable **topic** exchange `dashboard.events`.
4. The browser connects with STOMP `CONNECT` headers: `login` = user id, `passcode` = access JWT, `host` = vhost (default `/`).
5. Auth backend config (`rabbitmq.conf`) — internal users first (for PHP's own publisher account), then HTTP:

   ```ini
   auth_backends.1 = internal
   auth_backends.2 = http
   auth_http.http_method   = post
   auth_http.user_path     = http://php-internal/rabbitmq/user
   auth_http.vhost_path    = http://php-internal/rabbitmq/vhost
   auth_http.resource_path = http://php-internal/rabbitmq/resource
   auth_http.topic_path    = http://php-internal/rabbitmq/topic
   ```

   These PHP endpoints must be reachable **only from RabbitMQ** (private network). Each answers the plain text `allow` or `deny`:
   * `user`: verify the JWT in `password` (signature, `exp`, `aud`, `jti` not deny-listed in Redis) and that `sub` equals `username` → `allow`.
   * `vhost`: allow only your vhost.
   * `resource`: allow `configure`, `write`, `read` on queues named `stomp-subscription-*` (created by Web STOMP for each subscription) and `read` on exchange `dashboard.events`. Deny everything else (browsers can never publish).
   * `topic`: for `read` on `dashboard.events`, allow routing keys `analytics.#`, `system.#` and `notification.user.<username>` only, so a user can only receive their own notifications.
6. The frontend subscribes to:
   `/exchange/dashboard.events/analytics.#`, `/exchange/dashboard.events/system.#`, `/exchange/dashboard.events/notification.user.<userId>`.
7. PHP publishes JSON messages (`content_type: application/json`) using the event type as the routing key (user-specific notifications use `notification.user.<userId>`). The body is always:

   ```json
   { "type": "analytics.summary.updated", "data": { "page_views": 13700, "clicks": 9540, "conversion_rate": 65.4, "new_users": 9510 }, "ts": "2026-12-03T02:15:00Z" }
   ```

| `type` (routing key) | `data` |
|---|---|
| `analytics.summary.updated` | AnalyticsSummary |
| `analytics.conversions.updated` | ConversionsData |
| `analytics.performance.updated` | PerformanceData (the UI applies it only if `range` matches the selected range) |
| `system.announcement` | Announcement, or `null` to remove the banner |
| `notification.created` (routing key `notification.user.<userId>`) | NotificationItem |

Note: RabbitMQ checks the JWT when the WebSocket connects. An open connection stays open after the token expires; the frontend disconnects on logout. To force-disconnect a user, close their connections through the RabbitMQ management API.

### 9.5 Redis (PHP side only)

| Key pattern | Purpose | TTL |
|---|---|---|
| `refresh:{sha256(token)}` | refresh token → user id, family id | 14 days (or session) |
| `jwt:deny:{jti}` | revoked access tokens (logout) | until the token's `exp` |
| `ratelimit:login:{ip}:{email}` | `INCR` login attempts, block after 5 | 15 minutes |
| `cache:analytics:summary`, `cache:analytics:performance:{range}`, … | cached aggregates for the endpoints in 9.3 | 30–60 s |

When cached aggregates change, PHP publishes the matching `analytics.*` event to RabbitMQ so every open dashboard updates.

### 9.6 Production nginx (single origin)

```nginx
server {
  listen 443 ssl;
  http2 on;
  server_name dashboard.example.com;

  root /var/www/dashboard/dist;   # output of `bun run build`
  index index.html;

  add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self' wss://dashboard.example.com; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;
  add_header X-Content-Type-Options "nosniff" always;
  add_header Referrer-Policy "strict-origin-when-cross-origin" always;
  add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

  location / {
    try_files $uri $uri/ /index.html;
  }

  location /assets/ {
    expires 1y;
    add_header Cache-Control "public, immutable";
  }

  location /api/ {
    proxy_pass http://php_backend;            # your PHP-FPM / app server upstream
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
  }

  location /ws {
    proxy_pass http://rabbitmq:15674/ws;      # RabbitMQ Web STOMP
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 120s;
  }
}
```

`style-src 'unsafe-inline'` is required because ApexCharts and jsVectorMap inject style tags.

---

## 10. Build order, run and verify

### 10.1 Order of work for the AI

1. Section 4 steps 1–2 (delete demo files, copy `app.css`).
2. Config files (section 6).
3. `src/vite-env.d.ts`, `src/main.ts`.
4. `src/lib/*` in this order: `config.ts`, `types.ts`, `api/errors.ts`, `format.ts`, `charts.ts`, `navigation.ts`, `actions/clickOutside.ts`, `mock.ts`, `auth/auth.svelte.ts`, `api/http.ts`, `api/dashboard.ts`, `realtime/realtime.svelte.ts`, `stores/*`.
5. Components: `BrandLogo`, `PageTitle`, `Alert`, `Sidebar`, `Topbar`, `StatCard`, `ConversionsPanel`, `PerformancePanel`, `SessionsByCountry`.
6. Pages: `Login`, `ComingSoon`, `Analytics`, then `App.svelte`.
7. Run `bun run check` → fix until **0 errors and 0 warnings**.
8. Run `bun run dev`, open http://localhost:5173, sign in (mock mode) and go through the checklist below.
9. Run `bun run build` → must succeed.

### 10.2 Acceptance checklist

Visual (light mode, browser window about 1440 px wide):

- [ ] Sidebar 256 px, white, right border; brand at the top; collapse button on the right of the brand.
- [ ] Section labels `GENERAL`, `APPS`, `CUSTOM` in small grey uppercase.
- [ ] "Dashboards" expanded with a light purple gradient, blue house icon, chevron pointing up; "Analytics" dark, "Finance"/"Sales" grey.
- [ ] Topbar 68 px: grey search box on the left; moon, grid, bell with red badge, settings, history, round avatar with a green dot on the right.
- [ ] Title "Analytics" on the left, breadcrumb "Dashboards › Analytics" on the right.
- [ ] Four stat cards stacked on the left with the right icons/colours and values `13,647`, `9,526`, `65.2%`, `9.5k`.
- [ ] One card on the right split by a vertical line into Conversions (1/3) and Performance (2/3).
- [ ] Striped purple gauge with `65.2%` and "Returning Customer" in the bottom opening; `23.5k` / `41.05k`; grey "View Details" button.
- [ ] `1Y` active; teal one-line alert with "…"; purple columns + green smooth area; legend at the bottom.
- [ ] Sessions by Country card: world map with 5 purple countries, list with flags and progress bars.

Behaviour:

- [ ] Moon/sun toggles dark mode; charts and map recolour; the choice survives a reload.
- [ ] Collapse button → icon-only sidebar (desktop). Below 992 px the hamburger opens a drawer; backdrop click and Esc close it.
- [ ] `ALL/1M/6M/1Y` reload the chart; "View Data" changes the list and the map.
- [ ] In mock mode the stat numbers increase every ~8 s with a short purple flash; a new notification arrives every ~45 s and the badge increases; opening the bell resets the badge.
- [ ] The alert's × hides it for the rest of the browser session.
- [ ] Search "chat" + Enter goes to the Chat page (Coming soon placeholder).
- [ ] Logout returns to the login page; reload while logged in stays logged in.

Security:

- [ ] DevTools → Application → Local/Session Storage contain **no JWT** (only `theme`, `sidebar-collapsed`, `dismissed-announcement`, and `mock-session-user` in mock mode).
- [ ] With the real backend: every `/api` request has `Authorization: Bearer …`; an expired token triggers exactly one `/api/auth/refresh` and the original request is retried once.
- [ ] `bun audit` reports no vulnerabilities.

---

## 11. Troubleshooting

| Problem | Fix |
|---|---|
| `jsVectorMap is not defined` | The map file was imported statically. Use `loadMapLibrary()` exactly as in `SessionsByCountry.svelte`. |
| `$state is not defined` / runes error in a `.ts` file | The file must be named `*.svelte.ts`. |
| `svelte-check` complains about the TypeScript version | Keep `typescript@6.0.3`. TypeScript 7 is not supported by `svelte-check` 4.7.9. |
| Vite says the Node.js version is too old | Install Node 22.12+ or run `bun --bun run dev`. |
| Charts are empty or 0 px high | Never put the chart `<div bind:this>` inside an `{#if}` that is false at mount time. |
| Map is blank after collapsing the sidebar | Keep the `ResizeObserver` in `SessionsByCountry.svelte`. |
| `/ws` fails in dev | Start RabbitMQ with `rabbitmq_web_stomp`, check `DEV_PROXY_WS_TARGET`, or use mock mode. The status dot on the avatar shows yellow while reconnecting. |
| Endless redirects to login | The refresh cookie is not sent: it must be `Path=/api/auth`, no `Domain` attribute, same origin (Vite proxy in dev). Safari may refuse `Secure` cookies on `http://localhost`; test in Chrome/Firefox or run PHP over https. |
| PHP routes don't start with `/api` | Add the `rewrite` line shown in `vite.config.ts` and the matching nginx rewrite. |
| ApexCharts colours wrong in dark mode | Colours come from `readChartColors()`; never hard-code colours in chart options. |

---

## 12. Common mistakes to avoid

1. Writing `export let data` instead of `let { data } = $props()`.
2. Writing `on:click={...}` instead of `onclick={...}`.
3. Using `$:` reactive statements instead of `$derived` / `$effect`.
4. Adding `<style>` blocks or new CSS files.
5. Keeping chart instances in `$state` (they must be plain `let` variables).
6. Storing the access token in `localStorage` "to survive reloads" (the refresh cookie already does that).
7. Calling axios directly from components (always use `src/lib/api/dashboard.ts`).
8. Installing `redis`, `ioredis`, `amqplib` or any other package.
9. Static `import 'jsvectormap/dist/maps/world.js'` at the top of a file.
10. Forgetting to return a cleanup function (abort controllers, realtime unsubscribe, chart destroy).
11. Hard-coding colours in components instead of using classes and tokens from `app.css`.
12. Leaving `VITE_USE_MOCK=true` in production (`.env.production` sets it to false).
