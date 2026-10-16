import { AbstractControl, UntypedFormGroup, ValidationErrors, ValidatorFn } from '@angular/forms';
import { environment } from 'src/environments/environment';

/**
 * Minimum length of a NEW password (sign-up, reset, change). Mirrors the API
 * rule Password::defaults() set in apps/api AppServiceProvider.
 * Logins and the current password are not checked against it: accounts
 * created before this rule keep their shorter password.
 */
export const PASSWORD_MIN_LENGTH = 12;

export function passwordMatchValidator(): ValidatorFn {
  return (control: AbstractControl): ValidationErrors | null => {
    const password = control.get('password');
    const passwordConfirmation = control.get('password_confirmation');

    if (!password || !passwordConfirmation) {
      return null;
    }

    // Création d'un objet d'erreurs
    const errors: ValidationErrors = {};

    // Vérifier si les mots de passe correspondent
    if (password.value !== passwordConfirmation.value) {
      errors['password_not_match'] = true;
    }

    if (password.value && password.value.length < PASSWORD_MIN_LENGTH) {
      errors['password_length'] = true;
    }

    if (passwordConfirmation.value && passwordConfirmation.value.length < PASSWORD_MIN_LENGTH) {
      errors['confirmation_length'] = true;
    }

    // Validation d'email
    if (isEmail(password.value)) {
      errors['password_is_email'] = true;
    }

    if (isEmail(passwordConfirmation.value)) {
      errors['confirmation_is_email'] = true;
    }

    // Validation de lien
    if (isLink(password.value)) {
      errors['password_contains_link'] = true;
    }

    if (isLink(passwordConfirmation.value)) {
      errors['confirmation_contains_link'] = true;
    }

    // Validation de la force du mot de passe - en utilisant la fonction correcte
    const passwordStrengthErrors = passwordStrengthValidator(password);
    const confirmationStrengthErrors = passwordStrengthValidator(passwordConfirmation);

    if (passwordStrengthErrors) {
      errors['password_strength'] = true;
    }

    if (confirmationStrengthErrors) {
      errors['confirmation_strength'] = true;
    }

    // Application des erreurs si présentes
    if (Object.keys(errors).length > 0) {
      // Appliquer les erreurs spécifiques à chaque contrôle
      const passwordErrors = { ...(password.errors || {}) };
      const confirmationErrors = { ...(passwordConfirmation.errors || {}) };

      Object.keys(errors).forEach(key => {
        if (key.startsWith('password_')) {
          passwordErrors[key] = errors[key];
        }
        if (key.startsWith('confirmation_')) {
          confirmationErrors[key] = errors[key];
        }
        if (key === 'password_not_match') {
          passwordErrors[key] = errors[key];
          confirmationErrors[key] = errors[key];
        }
      });

      password.setErrors(Object.keys(passwordErrors).length > 0 ? passwordErrors : null);
      passwordConfirmation.setErrors(Object.keys(confirmationErrors).length > 0 ? confirmationErrors : null);

      return errors;
    }

    // Réinitialisation des erreurs si tout est valide
    password.setErrors(null);
    passwordConfirmation.setErrors(null);

    return null;
  };
}

export function isLink(value: string): boolean {
  if (!value) return false;
  // Regex améliorée pour détecter les URLs
  const linkRegex = /^(https?:\/\/)?(www\.)?([a-zA-Z0-9-]+(\.[a-zA-Z]{2,})+|localhost|\d{1,3}(\.\d{1,3}){3})(:\d+)?(\/\S*)?$/i;
  return linkRegex.test(value);
}


export function passwordStrengthValidator(control: AbstractControl): ValidationErrors | null {
  const value = control.value;
  if (!value) {
    return null;
  }

  const hasUpperCase = /[A-Z]+/.test(value);
  const hasLowerCase = /[a-z]+/.test(value);
  const hasNumeric = /[0-9]+/.test(value);
  const hasSpecialChar = /[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]+/.test(value);

  const passwordValid = hasUpperCase && hasLowerCase && hasNumeric && hasSpecialChar;

  return !passwordValid ? { passwordStrength: true } : null;
}

export function isEmail(value: string): boolean {
  if (!value) return false;
  // Regex pour la validation d'email
  const emailRegex = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/;
  return emailRegex.test(value);
}


// password.validator.ts
export function passwordMatchValidatorVerify(): ValidatorFn {
  return (control:AbstractControl) => {
    const password = control.parent?.get('password')?.value;
    const confirmPassword = control.value;
    return password === confirmPassword ? null : { passwordMismatch: true };
  }
}
export function newPasswordDifferentValidator(): ValidatorFn {
  return (control: AbstractControl): ValidationErrors | null => {
    // 1. Récupère le groupe parent (le formulaire entier)
    const formGroup = control.parent;

    if (!formGroup) {
      return null; // Pas de validation si pas de parent
    }

    // 2. Récupère les valeurs des champs
    const currentPassword = formGroup.get('current_password')?.value;
    const newPassword = formGroup.get('password')?.value;

    // 3. Compare les valeurs
    if (currentPassword && newPassword && currentPassword === newPassword) {
      return { sameAsCurrent: true }; // Erreur si identiques
    }
    
    return null; // Valide si différents
  };
}

/**
 * Format of a password field. `minLength` is PASSWORD_MIN_LENGTH for a new
 * password and 0 for an existing one (login, current password).
 */
export function passwordStrengthValidatorVerify(minLength: number = PASSWORD_MIN_LENGTH): ValidatorFn {
  return (control: AbstractControl): ValidationErrors | null => {
    const value = control.value;
    if (!value) return null;

    const errors: ValidationErrors = {};
    if (isLink(value)) errors['containsLink'] = true;
    if (isEmail(value)) errors['containsEmail'] = true;
    if (passwordStrengthValidator(control)) errors['passwordStrength'] = true;
    if (value.length < minLength) errors['invalidLength'] = true;
    return Object.keys(errors).length > 0 ? errors : null;
  };
}