import { NavigationItem, NavigationLink } from './navigation-item.interface';

/** Every link of the navigation tree, whatever its group or dropdown. */
function flattenLinks(items: NavigationItem[]): NavigationLink[] {
  return items.flatMap((item) =>
    item.type === 'link' ? [item] : flattenLinks(item.children)
  );
}

/**
 * The label of the navigation entry the URL belongs to: the entry whose
 * route is the URL or its closest ancestor (`/index/users/12` is titled by
 * `/index/users`). The home entry (`/index`) only titles itself, otherwise
 * it would title every page. Empty when no entry matches.
 */
export function pageTitleFor(items: NavigationItem[], url: string): string {
  const path = url.split('?')[0].split('#')[0].replace(/\/+$/, '') || '/';
  let best: NavigationLink | null = null;

  for (const link of flattenLinks(items)) {
    if (typeof link.route !== 'string') {
      continue;
    }

    const route = link.route.split('?')[0].replace(/\/+$/, '') || '/';
    const matches =
      path === route || (route !== '/index' && path.startsWith(route + '/'));

    if (matches && (best === null || route.length > best.route.length)) {
      best = { ...link, route };
    }
  }

  return best?.label ?? '';
}
