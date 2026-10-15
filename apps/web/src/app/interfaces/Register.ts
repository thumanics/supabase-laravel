import { Validators } from '@angular/forms';
import { FormlyFieldConfig } from '@ngx-formly/core';

// Step 1: Identité
export interface IdentiteModel {
  civilite: 'madame' | 'monsieur' | '';
  first_name: string;
  last_name: string;
}

// Step 2: Coordonnées
export interface CoordonneesModel {
  address: string;
  email: string;
  email_confirmation: string;
  /** The `selecte` field stores the whole Country object ({ country_code, ... }). */
  country: string | { country_code?: string } | null;
  phone: string;
}

// Step 3: Fonction
export interface FonctionModel {
  role:
    | 'avocat'
    | 'agent'
    | 'procedure_prejudicielle'
    | 'procedure_consultative'
    | '';
  professional_title: string;
  proof_document?: File | null;
}


// Modèle complet de registration
export interface RegisterUserModel {
  civilite: string;
  first_name: string;
  last_name: string;
  address: string;
  email: string;
  email_confirmation: string;
  country: string;
  phone: string;
  role: string;
  professional_title: string;
  proof_document?: File | null;
}

// ==================== FORMLY FIELDS ====================

// Step 1: Identité - Champs Formly
export const identiteFormlyFields: FormlyFieldConfig[] = [
  {
    key: 'civilite',
    type: 'radio',
    props: {
      label: 'register.identite.civilite.label',
      translate: true,
      required: true,
      options: [
        { value: 'madame', label: 'register.identite.civilite.madame' },
        { value: 'monsieur', label: 'register.identite.civilite.monsieur' }
      ]
    },
    validation: {
      messages: {
        required: 'register.identite.civilite.validation.required'
      }
    }
  },
  {
    fieldGroupClassName: 'grid grid-cols-1 md:grid-cols-2 gap-4',
    fieldGroup: [
      {
        key: 'first_name',
        type: 'input',
        props: {
          label: 'register.identite.first_name.label',
          placeholder: 'register.identite.first_name.placeholder',
          translate: true,
          required: true,
          minLength: 2,
          maxLength: 100
        },
        validation: {
          messages: {
            required: 'register.identite.first_name.validation.required',
            minLength: 'register.identite.first_name.validation.minLength',
            maxLength: 'register.identite.first_name.validation.maxLength'
          }
        }
      },
      {
        key: 'last_name',
        type: 'input',
        props: {
          label: 'register.identite.last_name.label',
          placeholder: 'register.identite.last_name.placeholder',
          translate: true,
          required: true,
          minLength: 2,
          maxLength: 100
        },
        validation: {
          messages: {
            required: 'register.identite.last_name.validation.required',
            minLength: 'register.identite.last_name.validation.minLength',
            maxLength: 'register.identite.last_name.validation.maxLength'
          }
        }
      }
    ]
  }
];

// Step 2: Coordonnées - Champs Formly
export const coordonneesFormlyFields: FormlyFieldConfig[] = [
  {
    key: 'address',
    type: 'input',
    props: {
      label: 'register.coordonnees.address.label',
      placeholder: 'register.coordonnees.address.placeholder',
      translate: true,
      required: true,
      rows: 3,
      minLength: 10,
      maxLength: 500
    },
    validation: {
      messages: {
        required: 'register.coordonnees.address.validation.required',
        minLength: 'register.coordonnees.address.validation.minLength',
        maxLength: 'register.coordonnees.address.validation.maxLength'
      }
    }
  },
  {
    key: 'email',
    type: 'email',
    props: {
      type: 'email',
      label: 'register.coordonnees.email.label',
      placeholder: 'register.coordonnees.email.placeholder',
      translate: true,
      required: true,
      minLength: 5,
      maxLength: 254
    },
    validation: {
      messages: {
        required: 'register.coordonnees.email.validation.required',
        email: 'register.coordonnees.email.validation.email',
        minLength: 'register.coordonnees.email.validation.minLength',
        maxLength: 'register.coordonnees.email.validation.maxLength'
      }
    },
    validators: {
      validation: [
        Validators.pattern('^[a-z0-9._%+-]+@[a-z0-9.-]+\\.[a-z]{2,4}$')
      ]
    }
  },
  {
    key: 'email_confirmation',
    type: 'email',
    props: {
      type: 'email',
      label: 'register.coordonnees.email_confirmation.label',
      placeholder: 'register.coordonnees.email_confirmation.placeholder',
      translate: true,
      required: true
    },
    validation: {
      messages: {
        required: 'register.coordonnees.email_confirmation.validation.required',
        emailMatch: 'register.coordonnees.email_confirmation.validation.match'
      }
    },
    validators: {
      validation: ['emailMatch']
    }
  },
  {
    fieldGroupClassName: 'grid grid-cols-1 md:grid-cols-2 gap-4',
    fieldGroup: [
      {
        key: 'country',
        type: 'selecte',
        props: {
          label: 'register.coordonnees.country.label',
          translate: true,
          required: true,
          icon: 'location_on'
        },
        validation: {
          messages: {
            required: 'register.coordonnees.country.validation.required'
          }
        }
      },
      {
        key: 'phone',
        type: 'input',
        props: {
          label: 'register.coordonnees.phone.label',
          placeholder: 'register.coordonnees.phone.placeholder',
          translate: true,
          required: true,
          minLength: 8,
          maxLength: 20
        },
        validation: {
          messages: {
            required: 'register.coordonnees.phone.validation.required',
            minLength: 'register.coordonnees.phone.validation.minLength',
            maxLength: 'register.coordonnees.phone.validation.maxLength'
          }
        }
      }
    ]
  }
];

// Step 3: Fonction - Champs Formly
export const fonctionFormlyFields: FormlyFieldConfig[] = [
  {
    key: 'role',
    type: 'radio',
    wrappers: [],
    props: {
      label: 'register.fonction.role.label',
      translate: true,
      required: true,
      options: [
        { value: '1', label: 'register.fonction.role.avocat' },
        { value: '2', label: 'register.fonction.role.agent' },
        {
          value: '3',
          label: 'register.fonction.role.procedure_prejudicielle'
        },
        {
          value: '4',
          label: 'register.fonction.role.procedure_consultative'
        }
      ]
    },
    validation: {
      messages: {
        required: 'register.fonction.role.validation.required'
      }
    }
  },
  {
    key: 'professional_title',
    type: 'input',
    props: {
      label: 'register.fonction.professional_title.label',
      placeholder: 'register.fonction.professional_title.placeholder',
      translate: true,
      required: true,
      rows: 3,
      minLength: 5,
      // Aligned with the API rule complement_commentaire max:255
      maxLength: 255
    },
    validation: {
      messages: {
        required: 'register.fonction.professional_title.validation.required',
        minLength: 'register.fonction.professional_title.validation.minLength',
        maxLength: 'register.fonction.professional_title.validation.maxLength'
      }
    }
  },
  {
    key: 'proof_document',
    type: 'file',
    props: {
      label: 'register.fonction.proof_document.label',
      translate: true,
      required: true,
      accept: '.pdf',
      maxSize: 3 * 1024 * 1024, // 3 GB
      description: 'register.fonction.proof_document.description'
    },
    validation: {
      messages: {
        required: 'register.fonction.proof_document.validation.required',
        fileSize: 'register.fonction.proof_document.validation.fileSize',
        fileType: 'register.fonction.proof_document.validation.fileType'
      }
    }
  }
];