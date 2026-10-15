/**
 * Formly Components Index
 *
 * Ce fichier centralise tous les exports des composants Formly personnalisés
 * pour faciliter les imports dans le reste de l'application.
 */

// Auth Components
export { EmailformlyTypeComponent } from './auth/emailformly-type/emailformly-type.component';
export { ForgotPasswordFormlyTypeComponent } from './auth/forgot-password-formly-type/forgot-password-formly-type.component';
export { PasswordformlyTypeComponent } from './auth/passwordformly-type/passwordformly-type.component';

// File Upload Component (the only upload field type: 'file')
export { FormlyFieldFileComponent } from './file-upload/formly-field-file.component';

// Form Controls Components
export { DatepickerFormlyComponent } from './form-controls/datepicker-formly/datepicker-formly.component';
export { DateRangePickerFormlyComponent } from './form-controls/date-range-picker-formly/date-range-picker-formly.component';
export { MaterialIconSelectComponent } from './form-controls/formly-icon-select/material-icon-select.component';
export { FormlySlideToggleComponent } from './form-controls/formly-slide-toggle/formly-slide-toggle.component';
export { TailwindColorSelectComponent } from './form-controls/formly-tailwind-color-select/tailwind-color-select.component';
export * from './form-controls/select-options/select-options.component';
export { FormlyButtonTypeComponent } from './form-controls/button-type/button-type.component';
export { CustomHtmlTypeComponent } from './form-controls/custom-html-type/custom-html-type.component';

// Repeater Components
export { FormlyRepeatCustomFieldComponent } from './repeaters/formly-repeat-custom-field/formly-repeat-custom-field.component';
export { FormlyRepeatDocumentComponent } from './repeaters/formly-repeat-document/formly-repeat-document.component';
