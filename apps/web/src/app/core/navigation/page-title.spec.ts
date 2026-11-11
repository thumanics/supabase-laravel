import { NavigationItem } from './navigation-item.interface';
import { pageTitleFor } from './page-title';

describe('pageTitleFor', () => {
  const items: NavigationItem[] = [
    {
      type: 'subheading',
      label: 'Général',
      children: [{ type: 'link', label: 'Tableau de bord', route: '/index' }]
    },
    {
      type: 'subheading',
      label: 'Accès',
      children: [
        { type: 'link', label: 'Utilisateurs', route: '/index/users' },
        {
          type: 'dropdown',
          label: 'Autorisation',
          children: [{ type: 'link', label: 'Rôles', route: '/index/role' }]
        }
      ]
    },
    {
      type: 'subheading',
      label: 'Exploitation',
      children: [
        { type: 'link', label: 'Journaux', route: '/index/studio/ops/logs' },
        { type: 'link', label: 'Jobs', route: '/index/studio/ops/jobs' }
      ]
    }
  ];

  it('titles a page with the entry of its exact route', () => {
    expect(pageTitleFor(items, '/index')).toBe('Tableau de bord');
    expect(pageTitleFor(items, '/index/users?page=2#top')).toBe('Utilisateurs');
    expect(pageTitleFor(items, '/index/studio/ops/jobs')).toBe('Jobs');
  });

  it('titles a sub-page with its closest entry, dropdowns included', () => {
    expect(pageTitleFor(items, '/index/users/ada/edit')).toBe('Utilisateurs');
    expect(pageTitleFor(items, '/index/role/3')).toBe('Rôles');
  });

  it('does not let the home entry title every page', () => {
    expect(pageTitleFor(items, '/index/settings')).toBe('');
    expect(pageTitleFor([], '/index')).toBe('');
  });
});
