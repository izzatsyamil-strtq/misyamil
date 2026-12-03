/** Hash-based router (/#/patients). No server rewrite rules needed. */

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

/** navigate('/patients'). replace=true does not add a browser history entry. */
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
