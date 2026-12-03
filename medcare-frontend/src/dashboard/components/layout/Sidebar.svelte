<script lang="ts">
  import BrandLogo from './BrandLogo.svelte';
  import { APP_NAME, DEFAULT_ROUTE, NAV_SECTIONS, type NavItem } from '../../navigation';
  import { router } from '../../router.svelte.js';

  /** A parent item is highlighted when one of its sub items is the current page */
  function isActive(item: NavItem): boolean {
    if (item.path) return router.path === item.path;
    return item.children?.some((child) => child.path === router.path) ?? false;
  }
</script>

<aside class="sidebar" aria-label="Main navigation">
  <div class="sidebar-header">
    <a class="sidebar-brand" href={'#' + DEFAULT_ROUTE} aria-label="{APP_NAME} home">
      <BrandLogo />
    </a>
  </div>

  <nav class="sidebar-body">
    {#each NAV_SECTIONS as section (section.title)}
      <div class="menu-title">{section.title}</div>
      <ul class="menu">
        {#each section.items as item (item.label)}
          {@const Icon = item.icon}
          {@const active = isActive(item)}
          <li class="menu-item">
            {#if item.path}
              <a
                class="menu-link"
                class:active
                href={'#' + item.path}
                aria-current={router.path === item.path ? 'page' : undefined}
              >
                <span class="menu-icon"><Icon size={20} strokeWidth={1.75} /></span>
                <span class="menu-text">{item.label}</span>
              </a>
            {:else}
              <span class="menu-link" class:active>
                <span class="menu-icon"><Icon size={20} strokeWidth={1.75} /></span>
                <span class="menu-text">{item.label}</span>
              </span>
            {/if}

            {#if item.children}
              <ul class="submenu">
                {#each item.children as child (child.path)}
                  <li>
                    <a
                      class="submenu-link"
                      class:active={router.path === child.path}
                      href={'#' + child.path}
                      aria-current={router.path === child.path ? 'page' : undefined}
                    >
                      {child.label}
                    </a>
                  </li>
                {/each}
              </ul>
            {/if}
          </li>
        {/each}
      </ul>
    {/each}
  </nav>
</aside>
