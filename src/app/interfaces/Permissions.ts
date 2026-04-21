import { FormlyFieldConfig } from "@ngx-formly/core";





export interface PermissionsModel {
    name: string;
    guard_name: string;
}

export const PermissionsFormlyFields: FormlyFieldConfig[] = [
    {

        key: 'name',
        type: 'input',
        props: {
            label: 'permission.label.name',
            placeholder: 'permission.placeholder.name',
            required: true,
            minLength: 4,
            maxLength: 50,
        },
        validation: {
            messages: {
                required: 'permission.validation.name_required',
                minlength: 'permission.validation.name_minlength',
                maxlength: 'permission.validation.name_maxlength',
            },
        },
    },
    {
        key: 'guard_name',
        type: 'input',
        props: {
            label: 'permission.label.guard_name',
            placeholder: 'permission.placeholder.guard_name',
            required: true,
            minLength: 4,
            maxLength: 50,
        },
        validation: {
            messages: {
                required: 'permission.validation.guard_name_required',
                minlength: 'permission.validation.guard_name_minlength',
                maxlength: 'permission.validation.guard_name_maxlength',
            },
        },
    },
];


export interface Permissions {
  id?: number;
  name: string;
  display_name?: string;
  guard_name: string;
}

export interface PermissionsModel {
  name: string;
  guard_name: string;
}

export const permissionFormlyFields: FormlyFieldConfig[] = [
  {
    key: 'name',
    type: 'input',
    props: {
      label: 'permission.label.name',
      placeholder: 'permission.placeholder.name',
      required: true,
      minLength: 4,
      maxLength: 50
    },
    validation: {
      messages: {
        required: 'permission.validation.name_required',
        minlength: 'permission.validation.name_minlength',
        maxlength: 'permission.validation.name_maxlength'
      }
    }
  }
  //   {
  //     key: 'guard_name',
  //     type: 'input',
  //     props: {
  //       label: 'Permission Guard Name',
  //       placeholder: 'Enter the guard name',
  //       required: true,
  //       minLength: 3,
  //       maxLength: 50
  //     },
  //     validation: {
  //       messages: {
  //         required: 'Guard name is required',
  //         minlength: 'Guard name must be at least 4 characters',
  //         maxlength: 'Guard name cannot exceed 50 characters'
  //       }
  //     }
  //   }
];

