import { Component } from '@angular/core';
import { CommonModule } from '@angular/common';

@Component({
  selector: 'vex-stores',
  standalone: true,
  imports: [CommonModule],
  template: `
    <div class="container">
      <h1>Stores</h1>
      <p>Stores module is under development.</p>
    </div>
  `,
  styles: [`
    .container {
      padding: 20px;
    }
  `]
})
export class StoresComponent {
  constructor() {}
}
