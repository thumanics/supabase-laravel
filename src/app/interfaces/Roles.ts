import { FormlyFieldConfig } from '@ngx-formly/core';

export interface Roles {
  id?: number;
  name: string;
  display_name: string;
  guard_name: string;
}

export interface RolesModel {
  name: string;
  guard_name: string;
}

export const rolesFormlyFields: FormlyFieldConfig[] = [
  {
    key: 'name',
    type: 'input',
    props: {
      label: 'role.label.name',
      placeholder: 'role.placeholder.name',
      translate: true,
      required: true,
      minLength: 4,
      maxLength: 50
    },
    validation: {
      messages: {
        required: 'role.validation.name.required',
        minLength: 'role.validation.name.minLength',
        maxLength: 'role.validation.name.maxLength'
      }
    }
  },
  {
    key: 'display_name',
    type: 'input',
    props: {
      label: 'role.label.display_name',
      placeholder: 'role.placeholder.display_name',
      translate: true,
      required: true,
      minLength: 4,
      maxLength: 50
    },
    validation: {
      messages: {
        required: 'role.validation.display_name.required',
        minLength: 'role.validation.display_name.minLength',
        maxLength: 'role.validation.display_name.maxLength'
      }
    }
  },
  {
    key: 'guard_name',
    type: 'input',
    props: {
      label: 'role.label.guard_name',
      placeholder: 'role.placeholder.guard_name',
      translate: true,
      required: true,
      minLength: 3,
      maxLength: 50
    },
    validation: {
      messages: {
        required: 'role.validation.guard_name.required',
        minLength: 'role.validation.guard_name.minLength',
        maxLength: 'role.validation.guard_name.maxLength'
      }
    }
  }
];
