import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter, Router } from '@angular/router';
import { importProvidersFrom } from '@angular/core';
import { TranslateModule } from '@ngx-translate/core';
import { PageTab, PageTabsComponent } from './page-tabs.component';

@Component({
  template: `<vex-page-tabs [tabs]="tabs()" [active]="active()" />`,
  imports: [PageTabsComponent]
})
class HostComponent {
  readonly tabs = signal<PageTab[]>([
    { key: 'one', label: 'One' },
    { key: 'two', label: 'Two', dot: true },
    { key: 'three', label: 'Three', hidden: true },
    { key: 'four', label: 'Four', count: 3 }
  ]);
  readonly active = signal('two');
}

describe('PageTabsComponent', () => {
  let fixture: ComponentFixture<HostComponent>;
  let host: HostComponent;

  const links = (): HTMLAnchorElement[] => Array.from((fixture.nativeElement as HTMLElement).querySelectorAll('a[mat-tab-link]'));

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [HostComponent],
      providers: [provideRouter([{ path: '**', children: [] }]), provideNoopAnimations(), importProvidersFrom(TranslateModule.forRoot())]
    }).compileComponents();
    await TestBed.inject(Router).navigateByUrl('/index/area?tab=two&filter=x#frag');
    fixture = TestBed.createComponent(HostComponent);
    host = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('draws one real link per visible tab and marks the active one', () => {
    expect(links().map((link) => link.textContent?.replace(/\s+/g, " ").trim())).toEqual(['One', 'Two', 'Four · 3']);
    expect(links().map((link) => link.classList.contains('mdc-tab--active'))).toEqual([false, true, false]);
    expect(links()[1].getAttribute('aria-selected')).toBe('true');

    host.active.set('four');
    fixture.detectChanges();
    expect(links().map((link) => link.classList.contains('mdc-tab--active'))).toEqual([false, false, true]);
  });

  it('does not show a hidden tab, and shows it again when it is no longer hidden', () => {
    expect(links().some((link) => link.textContent?.includes('Three'))).toBeFalse();
    host.tabs.update((tabs) => tabs.map((tab) => ({ ...tab, hidden: false })));
    fixture.detectChanges();
    expect(links().length).toBe(4);
  });

  it('puts a dot on the tab with unsaved changes only', () => {
    expect(links()[0].querySelector('.sp-tab-dot')).toBeNull();
    expect(links()[1].querySelector('[data-testid="tab-dot-two"]')).not.toBeNull();
  });

  it('links to ?tab=<key> and keeps the other query params and the fragment', () => {
    const href = links()[0].getAttribute('href') ?? '';
    expect(href).toContain('/index/area');
    expect(href).toContain('tab=one');
    expect(href).toContain('filter=x');
    expect(href).toContain('#frag');
  });

  it('opens a tab through the router when a link is clicked', async () => {
    links()[0].click();
    await fixture.whenStable();
    expect(TestBed.inject(Router).url).toContain('tab=one');
    expect(TestBed.inject(Router).url).toContain('filter=x');
  });
});
