import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { TranslateModule } from '@ngx-translate/core';
import { NameDialogComponent, NameDialogData } from './name-dialog.component';

describe('NameDialogComponent', () => {
  let fixture: ComponentFixture<NameDialogComponent>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<NameDialogComponent, string>>;

  const create = async (data: Partial<NameDialogData> = {}): Promise<void> => {
    dialogRef = jasmine.createSpyObj('MatDialogRef', ['close']);

    await TestBed.configureTestingModule({
      imports: [NameDialogComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: MatDialogRef, useValue: dialogRef },
        {
          provide: MAT_DIALOG_DATA,
          useValue: { title: 'New folder', label: 'Name', confirmLabel: 'Create', mode: 'segment', ...data }
        }
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(NameDialogComponent);
    fixture.detectChanges();
  };

  const type = (value: string): void => {
    const input: HTMLInputElement = fixture.nativeElement.querySelector('input');
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };

  const submitButton = (): HTMLButtonElement => fixture.nativeElement.querySelector('button[type="submit"]');

  it('closes with the trimmed name when the confirm button is clicked', async () => {
    await create();
    type(' abc ');

    submitButton().click();

    expect(dialogRef.close).toHaveBeenCalledOnceWith('abc');
  });

  it('cancels the native submit, which would reload the page', async () => {
    await create({ value: 'abc' });
    const form: HTMLFormElement = fixture.nativeElement.querySelector('form');
    const event = new Event('submit', { cancelable: true });

    form.dispatchEvent(event);

    expect(event.defaultPrevented).toBeTrue();
    expect(dialogRef.close).toHaveBeenCalledOnceWith('abc');
  });

  it('refuses a name that changes the folder level', async () => {
    await create();
    type('a/b');

    expect(fixture.componentInstance.control.hasError('invalidName')).toBeTrue();
    expect(submitButton().disabled).toBeTrue();

    fixture.componentInstance.submit();
    expect(dialogRef.close).not.toHaveBeenCalled();
  });

  it('accepts a destination path and trims each of its segments', async () => {
    await create({ mode: 'path' });
    type(' archive / 2026 /q1.txt ');

    submitButton().click();

    expect(dialogRef.close).toHaveBeenCalledOnceWith('archive/2026/q1.txt');
  });
});
