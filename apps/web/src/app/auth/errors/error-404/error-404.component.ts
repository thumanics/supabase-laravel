import { Component, OnInit, ChangeDetectionStrategy } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';

@Component({
  selector: 'vex-error404',
  templateUrl: './error-404.component.html',
  styleUrls: ['./error-404.component.scss'],
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [MatIconModule]
})
export class Error404Component implements OnInit {
  constructor() {}

  ngOnInit() {}
}
