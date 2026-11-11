import { Component, importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { FormlyConfig, FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { SettingRowWrapperComponent, toSettingRows } from './setting-row.wrapper';

@Component({
  imports: [ReactiveFormsModule, FormlyModule],
  template: `<formly-form [form]="form" [fields]="fields" [model]="model"></formly-form>`
})
class HostComponent {
  readonly form = new FormGroup({});
  readonly model: Record<string, unknown> = { name: 'Ada' };
  fields: FormlyFieldConfig[] = [];
}

describe('SettingRowWrapperComponent', () => {
  let fixture: ComponentFixture<HostComponent>;
  let config: FormlyConfig;

  const groups: FormlyFieldConfig[] = [
    {
      fieldGroupClassName: 'grid grid-cols-2',
      fieldGroup: [
        { key: 'name', type: 'input', className: 'w-full', props: { label: 'Name', required: true, placeholder: 'Your name' } },
        { key: 'city', type: 'input', props: { label: 'City', description: 'Where you live' } }
      ]
    },
    { key: 'note', type: 'textarea', wrappers: [], props: { label: 'Note' } }
  ];

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [HostComponent],
      providers: [importProvidersFrom(FormlyModule.forRoot(), FormlyMaterialModule), provideNoopAnimations()]
    }).compileComponents();

    config = TestBed.inject(FormlyConfig);
    fixture = TestBed.createComponent(HostComponent);
  });

  it('flattens the groups into one wrapped field per setting', () => {
    const rows = toSettingRows(groups, config);

    expect(rows.map((row) => row.key)).toEqual(['name', 'city', 'note']);
    expect(rows.every((row) => row.wrappers?.[0] === SettingRowWrapperComponent)).toBeTrue();
    // The wrappers of the type are kept behind the row, the field's own ones win.
    expect(rows[0].wrappers).toEqual([SettingRowWrapperComponent, 'form-field']);
    expect(rows[2].wrappers).toEqual([SettingRowWrapperComponent]);
    expect(rows[0].className).toBeUndefined();
  });

  it('moves the label and the help out of the control, without touching the source', () => {
    const [name, city] = toSettingRows(groups, config);

    expect(name.props?.label).toBeUndefined();
    expect(name.props?.['rowLabel']).toBe('Name');
    expect(name.props?.['rowHelp']).toBe('Your name');
    expect(city.props?.['rowHelp']).toBe('Where you live');
    expect(city.props?.description).toBeUndefined();
    expect(groups[0].fieldGroup?.[0].props?.label).toBe('Name');
    expect(groups[0].fieldGroup?.[0].wrappers).toBeUndefined();
  });

  it('renders one row per field: label and help on the left, the control on the right', () => {
    fixture.componentInstance.fields = toSettingRows(groups, config);
    fixture.detectChanges();

    const rows: HTMLElement[] = Array.from(fixture.nativeElement.querySelectorAll('.sp-row'));
    expect(rows.length).toBe(3);

    const name = fixture.nativeElement.querySelector('[data-testid="setting-name"]') as HTMLElement;
    const label = name.querySelector('.sp-row__text label') as HTMLLabelElement;
    const input = name.querySelector('input') as HTMLInputElement;
    expect(label.textContent).toContain('Name');
    expect(label.textContent).toContain('*');
    expect(name.querySelector('.sp-row__help')?.textContent).toContain('Your name');
    expect(input.value).toBe('Ada');
    // The label names the control, which carries no label of its own.
    expect(label.getAttribute('for')).toBe(input.id);
    expect(name.querySelector('mat-label')).toBeNull();

    const note = fixture.nativeElement.querySelector('[data-testid="setting-note"]') as HTMLElement;
    expect(note.querySelector('.sp-row__help')).toBeNull();
    expect(note.querySelector('textarea')).not.toBeNull();
  });
});
