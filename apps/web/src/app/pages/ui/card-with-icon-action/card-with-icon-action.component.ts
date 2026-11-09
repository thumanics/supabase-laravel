import { NgComponentOutlet } from '@angular/common';
import {
  Component,
  Input,
  ChangeDetectionStrategy,
  input,
  output
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { TranslateModule } from '@ngx-translate/core';
import { SharedModule } from 'src/app/shared/shared.module';
import { trigger, transition, style, animate } from '@angular/animations';
import { MatExpansionModule } from '@angular/material/expansion';

@Component({
  selector: 'vex-card-with-icon-action',
  imports: [
    MatIconModule,
    MatProgressBarModule,
    MatButtonModule,
    NgComponentOutlet,
    SharedModule,
    TranslateModule,
    MatExpansionModule
  ],
  templateUrl: './card-with-icon-action.component.html',
  styleUrl: './card-with-icon-action.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  animations: [
    trigger('fadeInUp', [
      transition(':enter', [
        style({ opacity: 0, transform: 'translateY(20px)' }),
        animate(
          '300ms ease-out',
          style({ opacity: 1, transform: 'translateY(0)' })
        )
      ]),
      transition(':leave', [
        style({ opacity: 1, transform: 'translateY(0)' }),
        animate(
          '200ms ease-in',
          style({ opacity: 0, transform: 'translateY(20px)' })
        )
      ])
    ])
  ]
})
export class CardWithIconActionComponent {
  readonly icon = input<string>('');
  readonly title = input<string>('');
  @Input() description: string = '';
  readonly component = input<any>();
  readonly actionText = input<string>('Modifier');

  readonly cancelled = output<void>();

  showComponent = false;
  toggleComponent() {
    this.showComponent = !this.showComponent;
    if (!this.showComponent) {
      this.cancelled.emit();
    }
  }
  onPanelClosed() {
    this.showComponent = false;
    this.cancelled.emit();
  }
}
