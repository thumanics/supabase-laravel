import {
  Component,
  HostBinding,
  ViewEncapsulation,
  ChangeDetectionStrategy,
  input
} from '@angular/core';

@Component({
  selector: 'vex-page-layout',
  template: '<ng-content></ng-content>',
  host: {
    class: 'vex-page-layout'
  },
  encapsulation: ViewEncapsulation.None,
  styleUrls: ['./vex-page-layout.component.scss'],
  changeDetection: ChangeDetectionStrategy.Eager,
  standalone: true
})
export class VexPageLayoutComponent {
  readonly mode = input<'card' | 'simple'>('simple');

  constructor() {}

  @HostBinding('class.vex-page-layout-card')
  get isCard() {
    return this.mode() === 'card';
  }

  @HostBinding('class.vex-page-layout-simple')
  get isSimple() {
    return this.mode() === 'simple';
  }
}
