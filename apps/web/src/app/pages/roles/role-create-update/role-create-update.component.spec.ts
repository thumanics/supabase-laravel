import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { TranslateModule } from '@ngx-translate/core';
import { RoleCreateUpdateComponent, RoleDialogData } from './role-create-update.component';
import { Role } from 'src/app/models/role.model';

/**
 * The roles page opens this dialog with `{ mode, role? }` and saves the
 * `{ model }` it closes with: a creation used to be taken for an update and
 * closed without `model`, so nothing was ever saved.
 */
describe('RoleCreateUpdateComponent', () => {
  function open(data: RoleDialogData): { component: RoleCreateUpdateComponent; close: jasmine.Spy } {
    const close = jasmine.createSpy('close');
    TestBed.configureTestingModule({
      imports: [RoleCreateUpdateComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), { provide: MAT_DIALOG_DATA, useValue: data }, { provide: MatDialogRef, useValue: { close } }]
    });
    const fixture = TestBed.createComponent(RoleCreateUpdateComponent);
    fixture.detectChanges();

    return { component: fixture.componentInstance, close };
  }

  it('creates: the mode is create, the guard defaults to api and the page receives a model', () => {
    const { component, close } = open({ mode: 'create' });

    expect(component.isCreateMode()).toBeTrue();
    expect(component.model.guard_name).toBe('api');

    component.model = { name: 'editor', display_name: 'Editor', guard_name: 'api' };
    component.createRole();

    expect(close).toHaveBeenCalledWith({ model: { name: 'editor', display_name: 'Editor', guard_name: 'api' } });
  });

  it('updates: the role is loaded and the page receives its id in the model', () => {
    const role = { id: 7, name: 'editor', display_name: 'Editor', guard_name: 'api' } as Role;
    const { component, close } = open({ mode: 'update', role });

    expect(component.isUpdateMode()).toBeTrue();
    expect(component.model.name).toBe('editor');

    component.model = { ...component.model, display_name: 'Chief editor' };
    component.updateRole();

    expect(close).toHaveBeenCalledWith({ model: { id: 7, name: 'editor', display_name: 'Chief editor', guard_name: 'api' } });
  });
});
