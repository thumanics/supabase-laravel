import {
  ChangeDetectionStrategy,
  ChangeDetectorRef,
  Component,
  DestroyRef,
  HostBinding,
  inject,
  Input,
  OnChanges,
  OnInit,
  SimpleChanges,
  input
} from '@angular/core';
import {
  NavigationDropdown,
  NavigationItem,
  NavigationLink
} from '../../../../core/navigation/navigation-item.interface';
import { dropdownAnimation } from '@vex/animations/dropdown.animation';
import {
  NavigationEnd,
  Router,
  RouterLink,
  RouterLinkActive
} from '@angular/router';
import { filter } from 'rxjs/operators';
import { NavigationService } from '../../../../core/navigation/navigation.service';

import { MatIconModule } from '@angular/material/icon';
import { MatRippleModule } from '@angular/material/core';
import { AsyncPipe, NgClass } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { WebsocketService } from 'src/app/services/websocket.service';
import { Observable } from 'rxjs';

@Component({
  selector: 'vex-sidenav-item',
  templateUrl: './sidenav-item.component.html',
  styleUrls: ['./sidenav-item.component.scss'],
  animations: [dropdownAnimation],
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MatRippleModule,
    RouterLinkActive,
    RouterLink,
    MatIconModule,
    NgClass,
    AsyncPipe
  ]
})
export class SidenavItemComponent implements OnInit, OnChanges {
  private router = inject(Router);
  private cd = inject(ChangeDetectorRef);
  private navigationService = inject(NavigationService);
  private websocketService = inject(WebsocketService);

  @Input({ required: true }) item!: NavigationItem;
  readonly level = input.required<number>();
  isOpen: boolean = false;
  isActive: boolean = false;

  isLink = this.navigationService.isLink;
  isDropdown = this.navigationService.isDropdown;
  isSubheading = this.navigationService.isSubheading;
  isCategory = this.navigationService.isCategory;

  private readonly destroyRef: DestroyRef = inject(DestroyRef);
  public unreadnotificationcount$ =
    this.websocketService.unreadCountNotificationSubject;

  readonly notificationCount$ = input<Observable<number>>();

  @HostBinding('class')
  get levelClass() {
    return `item-level-${this.level()}`;
  }

  /**
   * Routes of the other links of the menu: a link whose route is the start
   * of a deeper one (Settings `/index/settings` and Synchronisation
   * `/index/settings/sync`) is not highlighted while the deeper one is the
   * current page. The most specific entry wins.
   */
  private allRoutes: string[] = [];
  shadowed = false;

  private updateShadowed(): void {
    if (!this.isLink(this.item) || typeof this.item.route !== 'string') {
      return;
    }
    const prefix = this.item.route.replace(/\/+$/, '') + '/';
    const deeper = this.allRoutes.filter((route) => route.startsWith(prefix));
    const next = deeper.some((route) => this.router.isActive(route, { paths: 'subset', queryParams: 'ignored', fragment: 'ignored', matrixParams: 'ignored' }));
    if (next !== this.shadowed) {
      this.shadowed = next;
      this.cd.markForCheck();
    }
  }

  private collectRoutes(items: NavigationItem[], into: string[] = []): string[] {
    for (const item of items) {
      if (this.isLink(item) && typeof item.route === 'string') {
        into.push(item.route);
      } else if ('children' in item && Array.isArray(item.children)) {
        this.collectRoutes(item.children as NavigationItem[], into);
      }
    }
    return into;
  }

  ngOnInit() {
    this.navigationService.items$.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((items) => {
      this.allRoutes = this.collectRoutes(items);
      this.updateShadowed();
    });

    this.router.events
      .pipe(
        filter((event) => event instanceof NavigationEnd),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(() => this.updateShadowed());

    this.router.events
      .pipe(
        filter((event) => event instanceof NavigationEnd),
        filter(() => this.isDropdown(this.item)),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(() => this.onRouteChange());

    this.navigationService.openChange$
      .pipe(
        filter(() => this.isDropdown(this.item)),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe((item) => this.onOpenChange(item));
  }

  ngOnChanges(changes: SimpleChanges): void {
    if (
      changes &&
      Object.prototype.hasOwnProperty.call(changes, 'item') &&
      this.isDropdown(this.item)
    ) {
      this.onRouteChange();
    }
  }

  toggleOpen() {
    this.isOpen = !this.isOpen;
    this.navigationService.triggerOpenChange(this.item as NavigationDropdown);
    this.cd.markForCheck();
  }

  onOpenChange(item: NavigationDropdown) {
    if (this.isChildrenOf(this.item as NavigationDropdown, item)) {
      return;
    }

    if (this.hasActiveChilds(this.item as NavigationDropdown)) {
      return;
    }

    if (this.item !== item) {
      this.isOpen = false;
      this.cd.markForCheck();
    }
  }

  onRouteChange() {
    if (this.hasActiveChilds(this.item as NavigationDropdown)) {
      this.isActive = true;
      this.isOpen = true;
      this.navigationService.triggerOpenChange(this.item as NavigationDropdown);
      this.cd.markForCheck();
    } else {
      this.isActive = false;
      this.isOpen = false;
      this.navigationService.triggerOpenChange(this.item as NavigationDropdown);
      this.cd.markForCheck();
    }
  }

  isChildrenOf(parent: NavigationDropdown, item: NavigationDropdown): boolean {
    if (parent.children.indexOf(item) !== -1) {
      return true;
    }

    return parent.children
      .filter((child) => this.isDropdown(child))
      .some((child) => this.isChildrenOf(child as NavigationDropdown, item));
  }

  hasActiveChilds(parent: NavigationDropdown): boolean {
    return parent.children.some((child) => {
      if (this.isDropdown(child)) {
        return this.hasActiveChilds(child);
      }

      if (this.isLink(child) && !this.isFunction(child.route)) {
        return this.router.isActive(child.route as string, false);
      }
      return false; // Added for clarity
    });
  }

  isFunction(prop: NavigationLink['route']): boolean {
    return prop instanceof Function;
  }

  getBadgeValue(item: NavigationItem): Observable<number> | undefined {
    // D'abord, vérifier si l'item a son propre badge
    if (this.isLink(item) && item.badge) {
      return item.badge.value as Observable<number>;
    }

    // Sinon, utiliser les observables spécifiques basés sur la route
    if ('route' in item && item.route === '/index/notifications/all') {
      return this.notificationCount$();
    }
    return undefined;
  }
}
