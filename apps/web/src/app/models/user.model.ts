import { Validators } from '@angular/forms';
import { FormlyFieldConfig } from '@ngx-formly/core';

import { Roles } from '../interfaces/Roles';
import { Permissions } from '../interfaces/Permissions';

import { TranslateService } from '@ngx-translate/core';
import { environment } from 'src/environments/environment';
import { Language } from './language.model';
import { Country } from './country.model';

export class User {
  id: number;
  slug: string;
  first_name: string;
  last_name: string;
  email: string;
  phone?: string;
  confirmed?: boolean;
  is_blocked?: boolean;
  otp_enabled?: boolean;
  birthday?: Date | string | null;
  roles?: Roles[];
  roles_display?: string;
  permissions?: Permissions[];
  permissions_display?: string;
  photo?: string | File | null;
  available_countries: Country;
  /** packages/auth: ISO end of a temporary ban still running, else null. */
  banned_until?: string | null;
  invited_at?: string | null;
  /** Invited by an administrator: link pending, or accepted. */
  invitation_status?: 'invited' | 'accepted' | null;

  constructor(user: Partial<User>) {
    this.id = user.id ?? 0;
    this.slug = user.slug || '';
    this.last_name = user.last_name || '';
    this.first_name = user.first_name || '';
    this.email = user.email || '';
    this.confirmed = user.confirmed;
    this.is_blocked = user.is_blocked ?? false;
    this.otp_enabled = user.otp_enabled ?? false;
    this.banned_until = user.banned_until ?? null;
    this.invited_at = user.invited_at ?? null;
    this.invitation_status = user.invitation_status ?? null;
    this.roles = user.roles || [];
    this.roles_display = user.roles_display || '';
    this.permissions = user.permissions || [];
    this.permissions_display = user.permissions_display || '';
    this.photo = user.photo;
    this.phone = user.phone;

    this.available_countries = user.available_countries as Country;
  }
  get name() {
    let name = '';

    if (this.first_name && this.last_name) {
      name = this.first_name + ' ' + this.last_name;
    } else if (this.first_name) {
      name = this.first_name;
    } else if (this.last_name) {
      name = this.last_name;
    }

    return name;
  }

  set name(value) {}
}
export interface UserModel {
  id?: number;
  slug?: string;
  first_name: string;
  last_name: string;
  email: string;
  phone?: string;
  confirmed?: boolean;
  is_blocked?: boolean;
  otp_enabled?: boolean;
  birthday?: Date | string | null;
  roles?: Roles[];
  permissions?: Permissions[];
  photo?: string | File | null;
  languages?: Language[];
}

export const userFormlyFields: FormlyFieldConfig[] = [
  // Première ligne - Prénom et Nom
  {
    fieldGroupClassName: 'w-full grid grid-cols-2 gap-2 mb-6',
    fieldGroup: [
      {
        key: 'first_name',
        type: 'input',
        props: {
          label: 'user.label.first_name',
          placeholder: 'user.placeholder.first_name',
          required: true
        },
        validators: {
          validation: [
            Validators.required,
            Validators.minLength(4),
            Validators.maxLength(50)
          ]
        },
        validation: {
          messages: {
            required: 'user.validation.first_name_required',
            minlength: 'user.validation.first_name_minlength',
            maxlength: 'user.validation.first_name_maxlength'
          }
        },
        templateOptions: {
          icon: 'mat:person'
        }
      },
      {
        key: 'last_name',
        type: 'input',
        props: {
          label: 'user.label.last_name',
          placeholder: 'user.placeholder.last_name',
          required: true
        },
        validators: {
          validation: [
            Validators.required,
            Validators.minLength(4),
            Validators.maxLength(50)
          ]
        },
        validation: {
          messages: {
            required: 'user.validation.last_name_required',
            minlength: 'user.validation.last_name_minlength',
            maxlength: 'user.validation.last_name_maxlength'
          }
        }
      }
    ]
  },
  // Deuxième ligne - Email et Date de naissance
  {
    fieldGroupClassName: 'w-full grid grid-cols-2 gap-2 mb-6',
    fieldGroup: [
      {
        key: 'email',
        type: 'email',
        props: {
          label: 'user.label.email',
          placeholder: 'user.placeholder.email',
          required: true,
          type: 'email'
        },
        validators: {
          validation: [
            Validators.required,
            Validators.minLength(8),
            Validators.maxLength(254),
            Validators.pattern(/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/)
          ]
        },
        validation: {
          messages: {
            required: 'user.validation.email_required',
            minlength: 'user.validation.email_minlength',
            maxlength: 'user.validation.email_maxlength',
            pattern: 'user.validation.email_pattern'
          }
        }
      },
      {
        key: 'birthday',
        type: 'datepicker',
        props: {
          label: 'user.label.birthday',
          placeholder: 'user.placeholder.birthday',
          required: false,
          dateFormat: 'YYYY-MM-DD',
          minDate: new Date(1900, 0, 1),
          maxDate: new Date()
        },
        templateOptions: {
          icon: 'mat:calendar_today'
        }
      }
    ]
  },
  // Troisième ligne - Rôle et Permissions
  {
    fieldGroupClassName: 'w-full grid grid-cols-2 gap-2 mb-6',
    fieldGroup: [
      {
        key: 'roles',
        type: 'select',
        props: {
          label: 'user.label.roles',
          placeholder: 'user.placeholder.roles',
          required: true,
          multiple: true,
          options: []
        },
        validators: {
          validation: [Validators.required]
        },
        validation: {
          messages: {
            required: 'user.validation.roles_required'
          }
        }
      },
      {
        key: 'permissions',
        type: 'select',
        props: {
          label: 'user.label.permissions',
          placeholder: 'user.placeholder.permissions',
          // Optional: the API does not require any (`sometimes`) and access is
          // driven by the role. Requiring one kept the create button
          // disabled for an administrator who only chose the role.
          required: false,
          multiple: true,
          options: []
        }
      }
    ]
  },
  {
    key: 'is_blocked',
    type: 'slide-toggle',
    props: {
      label: 'user.label.is_blocked',
      required: false
    }
  },
  {
    key: 'otp_enabled',
    type: 'slide-toggle',
    props: {
      label: 'user.label.otp_enabled',
      required: false
    }
  },
  {
    key: 'photo',
    type: 'file',
    props: {
      label: 'user.label.photo',
      required: false,
      image: true,
      maxFileSize: environment.max_file_size
    }
  }
];

export function getUserFormlyFields(
  translate: TranslateService
): FormlyFieldConfig[] {
  return [
    // Première ligne - Prénom et Nom
    {
      fieldGroupClassName: 'w-full grid grid-cols-2 gap-2 mb-6',
      fieldGroup: [
        {
          key: 'first_name',
          type: 'input',
          props: {
            label: translate.instant('form.first_name.label'),
            required: true,
            minLength: 4,
            maxLength: 50,
            icon: 'person'
          },
          validators: {
            validation: [
              Validators.required,
              Validators.minLength(4),
              Validators.maxLength(50)
            ]
          },
          validation: {
            messages: {
              required: translate.instant(
                'form.first_name.validation.required'
              ),
              minLength: translate.instant(
                'form.first_name.validation.minLength'
              ),
              maxLength: translate.instant(
                'form.first_name.validation.maxLength'
              )
            }
          }
        },
        {
          key: 'last_name',
          type: 'input',
          props: {
            label: translate.instant('form.last_name.label'),
            required: true,
            minLength: 4,
            maxLength: 50,
            icon: 'person'
          },
          validators: {
            validation: [
              Validators.required,
              Validators.minLength(4),
              Validators.maxLength(50)
            ]
          },
          validation: {
            messages: {
              required: translate.instant('form.last_name.validation.required'),
              minLength: translate.instant(
                'form.last_name.validation.minLength'
              ),
              maxLength: translate.instant(
                'form.last_name.validation.maxLength'
              )
            }
          }
        }
      ]
    },
    // Deuxième ligne - Email et Rôle
    {
      fieldGroupClassName: 'w-full grid grid-cols-2 gap-2 mb-6',
      fieldGroup: [
        {
          key: 'email',
          type: 'input',
          props: {
            type: 'email',
            label: translate.instant('form.email.label'),
            required: true,
            minLength: 8,
            maxLength: 254,
            icon: 'email'
          },
          validators: {
            validation: [
              Validators.required,
              Validators.pattern(/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/)
            ]
          },
          validation: {
            messages: {
              required: translate.instant('form.email.validation.required'),
              minLength: translate.instant('form.email.validation.minLength'),
              maxLength: translate.instant('form.email.validation.maxLength'),
              pattern: translate.instant('form.email.validation.pattern')
            }
          }
        },
        {
          key: 'birthday',
          type: 'datepicker',
          props: {
            label: translate.instant('form.birthday.label'),
            placeholder: translate.instant('form.birthday.placeholder'),
            required: false,
            minDate: new Date(1900, 0, 1), // Date minimale
            maxDate: new Date(), // Date maximale
            datepickerOptions: {
              displayFormat: translate.instant('form.birthday.format')
            }
          },
          templateOptions: {
            icon: 'mat:calendar_today'
          },
          validators: {
            validation: [{ name: 'minDate' }, { name: 'maxDate' }]
          },
          validation: {
            messages: {
              minDate: translate.instant('form.birthday.validation.minDate'),
              maxDate: translate.instant('form.birthday.validation.maxDate')
            }
          },
          modelOptions: {
            updateOn: 'blur' // Cela aide à synchroniser les valeurs
          }
        },
        //   {
        //     key: 'dateRange',
        //     type: 'daterange',
        //     props: {
        //       label: 'Période',
        // startPlaceholder: 'Date début',
        // endPlaceholder: 'Date fin'
        //     },
        //   },
        {
          key: 'available_countries',
          type: 'selecte',
          props: {
            label: translate.instant('global.country'),
            required: false,
            icon: 'location_on'
          }
        },
        {
          key: 'phone',
          type: 'selecte',
          props: {
            label: translate.instant('global.phone'),
            required: false,
            icon: 'phone'
          }
        },
        {
          key: 'roles',
          type: 'select',
          props: {
            label: translate.instant('form.roles.label'),
            required: true,
            multiple: true,
            icon: 'badge',
            options: []
          },
          validators: {
            validation: [Validators.required]
          },
          validation: {
            messages: {
              required: translate.instant('form.roles.validation.required')
            }
          }
        },
        {
          key: 'permissions',
          type: 'select',
          props: {
            label: translate.instant('form.permissions.label'),
            // Optional: the API does not require any (`sometimes`) and access
            // is driven by the role. Requiring one kept the create button
            // disabled for an administrator who had only chosen the role.
            required: false,
            multiple: true,
            options: [] // Will be populated dynamically
          }
        }
      ]
    },
    // Toggles - Blocage et OTP
    {
      fieldGroupClassName: 'w-full grid grid-cols-2 gap-4 mb-6',
      fieldGroup: [
        {
          key: 'is_blocked',
          type: 'slide-toggle',
          props: {
            label: 'form.is_blocked.label'
          }
        },
        {
          key: 'otp_enabled',
          type: 'slide-toggle',
          props: {
            label: 'form.otp_enabled.label'
          }
        }
      ]
    },
    // Photo de profil
    {
      key: 'photo',
      type: 'file',
      props: {
        label: translate.instant('form.photo.label'),
        required: false,
        image: true,
        maxFileSize: environment.max_file_size
      }
    }
  ];
}
