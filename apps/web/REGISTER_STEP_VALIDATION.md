# Système de Validation par Étapes - Register

Ce document explique comment implémenter la validation par étapes pour le formulaire d'inscription en utilisant les endpoints backend déjà existants.

## 📋 Architecture Actuelle

### Backend (Laravel)

Le `CompteInscriptionController` fournit 3 endpoints de validation par étape:

1. **POST `/api/identify-validate`** - Valide l'identité (Step 1)
   - `first_name` (required, string, 2-255 chars)
   - `last_name` (required, string, 2-255 chars)
   - `gender` (required)

2. **POST `/api/contact-validate`** - Valide les coordonnées (Step 2)
   - `adresse` (required, min 3 chars)
   - `coordonee_courriel` (required, email, unique, confirmed)
   - `coordonee_courriel_confirmation` (required, email)
   - `coordonee_telephone` (required, string)

3. **POST `/api/comment-validate`** - Valide le commentaire (Step 3)
   - `complement_commentaire` (string, max 255)

4. **POST `/api/compte-inscription`** - Soumet le formulaire complet
   - Tous les champs ci-dessus + fichiers

### Frontend (Angular)

Le `RegisterComponent` utilise déjà `MatStepper` avec 4 étapes:

1. **Identité** - `identiteFormGroup`
2. **Coordonnées** - `coordonneesFormGroup`
3. **Fonction** - `fonctionFormGroup`
4. **Instructions** - `instructionFormGroup`

## 🎯 Objectif

Intégrer les validations backend à chaque changement d'étape pour:
- ✅ Valider les données avant de passer à l'étape suivante
- ✅ Afficher les erreurs en temps réel
- ✅ Éviter les soumissions invalides
- ✅ Améliorer l'UX avec feedback immédiat

## 🔧 Implémentation

### 1. Créer le Service de Validation

**Fichier**: `src/app/services/register-validation.service.ts`

```typescript
import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from 'src/environments/environment';

export interface ValidationResponse {
  statut: boolean;
  first_name?: string[];
  last_name?: string[];
  gender?: string[];
  adresse?: string[];
  coordonee_courriel?: string[];
  coordonee_telephone?: string[];
  complement_commentaire?: string[];
}

@Injectable({
  providedIn: 'root'
})
export class RegisterValidationService {
  private apiUrl = environment.apiUrl;

  constructor(private http: HttpClient) {}

  validateIdentity(data: {
    first_name: string;
    last_name: string;
    gender: string;
  }): Observable<ValidationResponse> {
    return this.http.post<ValidationResponse>(
      `${this.apiUrl}/identify-validate`,
      data
    );
  }

  validateContact(data: {
    adresse: string;
    coordonee_courriel: string;
    coordonee_courriel_confirmation: string;
    coordonee_telephone: string;
  }): Observable<ValidationResponse> {
    return this.http.post<ValidationResponse>(
      `${this.apiUrl}/contact-validate`,
      data
    );
  }

  validateComment(data: {
    complement_commentaire?: string;
  }): Observable<ValidationResponse> {
    return this.http.post<ValidationResponse>(
      `${this.apiUrl}/comment-validate`,
      data
    );
  }
}
```

### 2. Modifier le RegisterComponent

**Fichier**: `src/app/auth/register/register.component.ts`

Ajouter les méthodes de validation:

```typescript
import { RegisterValidationService } from 'src/app/services/register-validation.service';

export class RegisterComponent implements OnDestroy {
  // ... existing code

  // Ajouter dans le constructor
  constructor(
    // ... existing services
    private registerValidationService: RegisterValidationService
  ) {
    // ... existing code
  }

  /**
   * Valide l'étape Identité avant de passer à l'étape suivante
   */
  validateIdentityStep(): Observable<boolean> {
    if (!this.identiteFormGroup.valid) {
      return of(false);
    }

    const data = {
      first_name: this.identiteModel.first_name,
      last_name: this.identiteModel.last_name,
      gender: this.identiteModel.civilite
    };

    return this.registerValidationService.validateIdentity(data).pipe(
      map(response => {
        if (!response.statut) {
          // Afficher les erreurs dans le formulaire
          this.setFormErrors(this.identiteFormGroup, {
            first_name: response.first_name,
            last_name: response.last_name,
            civilite: response.gender
          });
          return false;
        }
        return true;
      }),
      catchError(error => {
        this.snackbar.open(
          'Erreur de validation. Veuillez réessayer.',
          'Fermer',
          { duration: 3000 }
        );
        return of(false);
      })
    );
  }

  /**
   * Valide l'étape Coordonnées avant de passer à l'étape suivante
   */
  validateCoordoneesStep(): Observable<boolean> {
    if (!this.coordonneesFormGroup.valid) {
      return of(false);
    }

    const data = {
      adresse: this.coordonneesModel.address,
      coordonee_courriel: this.coordonneesModel.email,
      coordonee_courriel_confirmation: this.coordonneesModel.email_confirmation,
      coordonee_telephone: this.coordonneesModel.phone
    };

    return this.registerValidationService.validateContact(data).pipe(
      map(response => {
        if (!response.statut) {
          // Afficher les erreurs dans le formulaire
          this.setFormErrors(this.coordonneesFormGroup, {
            address: response.adresse,
            email: response.coordonee_courriel,
            phone: response.coordonee_telephone
          });
          return false;
        }
        return true;
      }),
      catchError(error => {
        this.snackbar.open(
          'Erreur de validation. Veuillez réessayer.',
          'Fermer',
          { duration: 3000 }
        );
        return of(false);
      })
    );
  }

  /**
   * Valide l'étape Fonction (si nécessaire)
   */
  validateFonctionStep(): Observable<boolean> {
    // Pas de validation backend pour l'instant
    // Peut être ajouté plus tard si nécessaire
    return of(this.fonctionFormGroup.valid);
  }

  /**
   * Méthode utilitaire pour définir les erreurs du formulaire
   */
  private setFormErrors(
    formGroup: FormGroup,
    errors: { [key: string]: string[] | undefined }
  ): void {
    Object.keys(errors).forEach(key => {
      const control = formGroup.get(key);
      const errorMessages = errors[key];

      if (control && errorMessages && errorMessages.length > 0) {
        control.setErrors({
          backend: errorMessages[0]
        });
        control.markAsTouched();
      }
    });
  }
}
```

### 3. Modifier le Template HTML

**Fichier**: `src/app/auth/register/register.component.html`

Ajouter des handlers sur les boutons "Suivant":

```html
<mat-horizontal-stepper #stepper>
  <!-- Étape 1: Identité -->
  <mat-step [stepControl]="identiteFormGroup">
    <form [formGroup]="identiteFormGroup">
      <ng-template matStepLabel>Identité</ng-template>

      <formly-form
        [form]="identiteFormGroup"
        [fields]="identiteFields"
        [model]="identiteModel">
      </formly-form>

      <div class="flex justify-end gap-2 mt-4">
        <button
          mat-raised-button
          color="primary"
          (click)="onNextStep(stepper, 'identity')"
          [disabled]="isLoading">
          <span *ngIf="!isLoading">Suivant</span>
          <mat-spinner *ngIf="isLoading" diameter="20"></mat-spinner>
        </button>
      </div>
    </form>
  </mat-step>

  <!-- Étape 2: Coordonnées -->
  <mat-step [stepControl]="coordonneesFormGroup">
    <form [formGroup]="coordonneesFormGroup">
      <ng-template matStepLabel>Coordonnées</ng-template>

      <formly-form
        [form]="coordonneesFormGroup"
        [fields]="coordonneesFields"
        [model]="coordonneesModel">
      </formly-form>

      <div class="flex justify-between gap-2 mt-4">
        <button mat-button matStepperPrevious>Précédent</button>
        <button
          mat-raised-button
          color="primary"
          (click)="onNextStep(stepper, 'contact')"
          [disabled]="isLoading">
          <span *ngIf="!isLoading">Suivant</span>
          <mat-spinner *ngIf="isLoading" diameter="20"></mat-spinner>
        </button>
      </div>
    </form>
  </mat-step>

  <!-- Étape 3: Fonction -->
  <mat-step [stepControl]="fonctionFormGroup">
    <form [formGroup]="fonctionFormGroup">
      <ng-template matStepLabel>Fonction</ng-template>

      <formly-form
        [form]="fonctionFormGroup"
        [fields]="fonctionFields"
        [model]="fonctionModel">
      </formly-form>

      <div class="flex justify-between gap-2 mt-4">
        <button mat-button matStepperPrevious>Précédent</button>
        <button
          mat-raised-button
          color="primary"
          (click)="onNextStep(stepper, 'function')"
          [disabled]="isLoading">
          <span *ngIf="!isLoading">Suivant</span>
          <mat-spinner *ngIf="isLoading" diameter="20"></mat-spinner>
        </button>
      </div>
    </form>
  </mat-step>

  <!-- Étape 4: Instructions -->
  <mat-step [stepControl]="instructionFormGroup">
    <form [formGroup]="instructionFormGroup">
      <ng-template matStepLabel>Instructions</ng-template>

      <formly-form
        [form]="instructionFormGroup"
        [fields]="instructionFields"
        [model]="instructionModel">
      </formly-form>

      <div class="flex justify-between gap-2 mt-4">
        <button mat-button matStepperPrevious>Précédent</button>
        <button
          mat-raised-button
          color="primary"
          (click)="submit()"
          [disabled]="isLoading || !instructionFormGroup.valid">
          <span *ngIf="!isLoading">S'inscrire</span>
          <mat-spinner *ngIf="isLoading" diameter="20"></mat-spinner>
        </button>
      </div>
    </form>
  </mat-step>
</mat-horizontal-stepper>
```

### 4. Ajouter la méthode onNextStep

```typescript
/**
 * Gère le passage à l'étape suivante avec validation backend
 */
onNextStep(stepper: MatStepper, step: 'identity' | 'contact' | 'function'): void {
  this.isLoading = true;

  let validation$: Observable<boolean>;

  switch (step) {
    case 'identity':
      validation$ = this.validateIdentityStep();
      break;
    case 'contact':
      validation$ = this.validateCoordoneesStep();
      break;
    case 'function':
      validation$ = this.validateFonctionStep();
      break;
  }

  validation$.pipe(
    takeUntil(this.destroy$)
  ).subscribe({
    next: (isValid) => {
      this.isLoading = false;
      if (isValid) {
        stepper.next();
      }
    },
    error: () => {
      this.isLoading = false;
    }
  });
}
```

## 🎨 Affichage des Erreurs Backend

Les erreurs backend seront automatiquement affichées par Formly grâce à la méthode `setFormErrors()` qui utilise `control.setErrors()`.

### Exemple de style pour les erreurs

```scss
// register.component.scss

.mat-form-field-invalid {
  .mat-error {
    color: #f44336;
    font-size: 12px;
    margin-top: 4px;
  }
}

.validation-message {
  background-color: #ffebee;
  border-left: 4px solid #f44336;
  padding: 12px;
  margin: 16px 0;
  border-radius: 4px;

  .error-text {
    color: #c62828;
    font-size: 14px;
  }
}
```

## 📝 Mapping des Champs

### Frontend → Backend

| Frontend Field | Backend Field |
|---|---|
| `identiteModel.first_name` | `first_name` |
| `identiteModel.last_name` | `last_name` |
| `identiteModel.civilite` | `gender` |
| `coordonneesModel.address` | `adresse` |
| `coordonneesModel.email` | `coordonee_courriel` |
| `coordonneesModel.email_confirmation` | `coordonee_courriel_confirmation` |
| `coordonneesModel.phone` | `coordonee_telephone` |

## ✅ Avantages

1. **Validation en temps réel** - Les erreurs sont détectées avant la soumission finale
2. **Meilleure UX** - L'utilisateur n'a pas à remplir tout le formulaire pour voir les erreurs
3. **Vérification unique de l'email** - Détecte immédiatement si l'email existe déjà
4. **Feedback immédiat** - Les erreurs backend sont affichées instantanément
5. **Moins de charge serveur** - Validation par étape au lieu d'une validation massive
6. **Code maintenable** - Séparation claire entre validation frontend et backend

## 🚀 Prochaines Étapes

1. Créer le service `RegisterValidationService`
2. Ajouter les imports nécessaires dans `RegisterComponent`
3. Implémenter les méthodes de validation
4. Modifier le template HTML
5. Tester chaque étape individuellement
6. Gérer les cas d'erreur spécifiques (email déjà utilisé, etc.)

## 🐛 Gestion des Erreurs

### Email déjà utilisé

```typescript
if (!response.statut && response.coordonee_courriel) {
  const errorMsg = response.coordonee_courriel[0];
  if (errorMsg.includes('already registered')) {
    this.snackbar.open(
      'Cet email est déjà utilisé. Veuillez en choisir un autre.',
      'Fermer',
      { duration: 5000, panelClass: ['error-snackbar'] }
    );
  }
}
```

### Timeout réseau

```typescript
catchError(error => {
  if (error.status === 0) {
    this.snackbar.open(
      'Problème de connexion. Vérifiez votre réseau.',
      'Fermer',
      { duration: 5000 }
    );
  }
  return of(false);
})
```

## 📚 Ressources

- [Angular MatStepper](https://material.angular.io/components/stepper/overview)
- [Formly Error Handling](https://formly.dev/guide/validation)
- [Laravel Validation](https://laravel.com/docs/validation)
