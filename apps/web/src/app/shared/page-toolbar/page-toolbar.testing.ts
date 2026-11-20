import { EnvironmentProviders, Provider } from '@angular/core';
import { provideRouter } from '@angular/router';
import { VexConfigService } from '@vex/config/vex-config.service';
import { BehaviorSubject, of } from 'rxjs';
import { NavigationItem } from 'src/app/core/navigation/navigation-item.interface';
import { NavigationService } from 'src/app/core/navigation/navigation.service';

/**
 * What a spec needs to render a screen that holds a `vex-page-toolbar`: the
 * Vex config the secondary toolbar reads, the router its breadcrumbs link with and the sidebar items the group crumb
 * comes from (none by default). Put it in the `providers` of the TestBed.
 */
export function providePageToolbarTesting(items: NavigationItem[] = []): (Provider | EnvironmentProviders)[] {
  return [
    provideRouter([]),
    { provide: NavigationService, useValue: { items$: of(items) } },
    {
      provide: VexConfigService,
      useValue: {
        config$: new BehaviorSubject({ toolbar: { fixed: true }, layout: 'vertical' }),
        select: () => of('vertical')
      }
    }
  ];
}
