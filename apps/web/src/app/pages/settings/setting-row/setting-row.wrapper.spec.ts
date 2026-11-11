import { Component, importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { TranslateModule } from '@ngx-translate/core';
import { ValidationFormly } from 'src/app/interfaces/ValidationFormly';
import { SettingRowWrapperComponent, toSettingFields } from './setting-row.wrapper';

@Component({
  imports: [ReactiveFormsModule, FormlyModule],
  template: `<formly-form [form]="form" [fields]="fields" [model]="model"></formly-form>`
})
class HostComponent {
  readonly form = new FormGroup({});
  readonly model: Record<string, unknown> = { name: 'Ada', active: true };
  fields: FormlyFieldConfig[] = [];
}

describe('toSettingFields', () => {
  let fixture: ComponentFixture<HostComponent>;

  const groups: FormlyFieldConfig[] = [
    {
      fieldGroupClassName: 'grid grid-cols-2',
      fieldGroup: [
        { key: 'name', type: 'input', className: 'w-full', props: { label: 'Name', required: true, placeholder: 'Your name' } },
        { key: 'city', type: 'input', props: { label: 'City', description: 'Where you live' } }
      ]
    },
    { key: 'note', type: 'textarea', props: { label: 'Note' } },
    { key: 'active', type: 'checkbox', props: { label: 'Active', description: 'Open to everyone' } }
  ];

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [HostComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot(), FormlyModule.forRoot(ValidationFormly), FormlyMaterialModule),
        provideNoopAnimations()
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(HostComponent);
  });

  it('flattens the groups into one grid cell per setting', () => {
    const fields = toSettingFields(groups);

    expect(fields.map((field) => field.key)).toEqual(['name', 'city', 'note', 'active']);
    expect(fields[0].className).toBe('sp-field setting-name');
    expect(fields[2].className).toBe('sp-field setting-note sp-field--full');
    // Text fields keep their Material rendering: no wrapper added, label untouched.
    expect(fields[0].wrappers).toBeUndefined();
    expect(fields[0].props?.label).toBe('Name');
    expect(fields[1].props?.description).toBe('Where you live');
  });

  it('turns a boolean into a switch on a full-width row, without touching the source', () => {
    const active = toSettingFields(groups)[3];

    expect(active.type).toBe('slide-toggle');
    expect(active.wrappers).toEqual([SettingRowWrapperComponent]);
    expect(active.className).toBe('sp-field setting-active sp-field--full');
    expect(active.props?.label).toBeUndefined();
    expect(active.props?.['rowLabel']).toBe('Active');
    expect(active.props?.['rowHelp']).toBe('Open to everyone');
    expect(groups[2].type).toBe('checkbox');
    expect(groups[0].fieldGroup?.[0].className).toBe('w-full');
  });

  it('renders Material fields with a floating label, and the switch on its row', () => {
    fixture.componentInstance.fields = toSettingFields(groups);
    fixture.detectChanges();
    const host: HTMLElement = fixture.nativeElement;

    const name = host.querySelector('formly-field.setting-name') as HTMLElement;
    expect(name.querySelector('mat-form-field mat-label')?.textContent).toContain('Name');
    expect((name.querySelector('input') as HTMLInputElement).value).toBe('Ada');
    expect(name.querySelector('.sp-row')).toBeNull();
    expect(host.querySelector('formly-field.setting-note textarea')).not.toBeNull();

    const rows = host.querySelectorAll('.sp-row');
    expect(rows.length).toBe(1);
    const active = host.querySelector('formly-field.setting-active') as HTMLElement;
    expect(active.querySelector('.sp-row__text label')?.textContent).toContain('Active');
    expect(active.querySelector('.sp-row__help')?.textContent).toContain('Open to everyone');
    expect(active.querySelector('.sp-row__control mat-slide-toggle')).not.toBeNull();
    expect(active.querySelector('input[type="checkbox"]')).toBeNull();
  });
});
