import {
  Component,
  OnChanges,
  OnInit,
  SimpleChanges,
  ChangeDetectionStrategy,
  input,
  output
} from '@angular/core';
import { FormGroup } from '@angular/forms';
import { FormlyFieldConfig } from '@ngx-formly/core';

import { ReactiveFormsModule } from '@angular/forms';
import { FormlyModule } from '@ngx-formly/core';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { MatInputModule } from '@angular/material/input';
import { MatIconModule } from '@angular/material/icon';

@Component({
  selector: 'vex-search-bar',
  imports: [
    ReactiveFormsModule,
    FormlyModule,
    FormlyMatInputModule,
    MatInputModule,
    MatIconModule
  ],
  templateUrl: './search-bar.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './search-bar.component.scss'
})
export class SearchBarComponent implements OnChanges, OnInit {
  readonly placeholder = input<string>('');
  readonly value = input<string>('');
  readonly searchChange = output<string>();

  form = new FormGroup({});
  model = { search: '' };

  fields: FormlyFieldConfig[] = [
    {
      key: 'search',
      type: 'input',
      props: {
        placeholder: this.placeholder(),
        appearance: 'outline',
        floatLabel: 'always',
        hideRequiredMarker: true,
        addonLeft: {
          class: 'text-secondary',
          text: 'search'
        }
      }
    }
  ];

  ngOnInit() {
    // Mettre à jour le placeholder si il est fourni en input
    const placeholder = this.placeholder();
    if (placeholder && this.fields[0].props) {
      this.fields[0].props!.placeholder = placeholder;
    }
  }

  ngOnChanges(changes: SimpleChanges) {
    // Réinitialiser le model quand la valeur change depuis l'extérieur
    const value = this.value();
    if (changes['value'] && this.model.search !== value) {
      this.model = { search: value };
    }
  }

  onModelChange(model: any) {
    this.searchChange.emit(model.search);
  }
}
