import {
  Component,
  Input,
  signal,
  ChangeDetectionStrategy,
  input
} from '@angular/core';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import {
  VexBreadcrumbsComponent,
  BreadcrumbItem
} from '@vex/components/vex-breadcrumbs/vex-breadcrumbs.component';

import { FormsModule, ReactiveFormsModule } from '@angular/forms';
import { VexPageLayoutHeaderDirective } from '@vex/components/vex-page-layout/vex-page-layout-header.directive';
import { VexPageLayoutComponent } from '@vex/components/vex-page-layout/vex-page-layout.component';
import { SharedModule } from 'src/app/shared/shared.module';

@Component({
  selector: 'vex-page-header',
  imports: [
    MatButtonToggleModule,
    VexBreadcrumbsComponent,
    VexPageLayoutHeaderDirective,
    FormsModule,
    ReactiveFormsModule,
    SharedModule
  ],
  templateUrl: './page-header.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './page-header.component.scss'
})
export class PageHeaderComponent {
  readonly title = input<string | undefined>('');
  readonly breadcrumbs = input<(string | BreadcrumbItem)[]>(['Dashboard']);
  readonly showLayoutToggle = input<boolean>(true);
  @Input() layoutControl: any;
}
