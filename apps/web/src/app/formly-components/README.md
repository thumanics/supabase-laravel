# Formly Components

Ce répertoire contient les types de champs Formly génériques de l'application, organisés par catégorie.

## Structure

```
formly-components/
├── auth/                           # Champs des écrans d'authentification
│   ├── emailformly-type/           # Champ email
│   ├── passwordformly-type/        # Champ mot de passe
│   └── forgot-password-formly-type/ # Champ enregistré sous le type `url`
│
├── file-upload/
│   └── formly-field-file.component.ts # Unique champ d'upload (FilePond), type `file`
│
├── form-controls/                  # Contrôles de formulaire
│   ├── button-type/                # Bouton (type `button-type`)
│   ├── custom-html-type/           # HTML assaini
│   ├── date-range-picker-formly/   # Plage de dates
│   ├── datepicker-formly/          # Date
│   ├── formly-icon-select/         # Sélecteur d'icônes Material
│   ├── formly-slide-toggle/        # Interrupteur
│   ├── formly-tailwind-color-select/ # Sélecteur de couleurs Tailwind
│   ├── info-box-type/              # Encadré d'information
│   ├── quill-editor-type/          # Éditeur riche
│   └── select-options/             # Sélecteur avec recherche / téléphone
│
├── repeaters/                      # Répéteurs
│   ├── formly-repeat-custom-field/
│   └── formly-repeat-document/
│
├── wrappers/custom-wrapper/
├── index.ts                        # Export centralisé
└── README.md
```

Tous les types sont enregistrés dans `src/app/interfaces/ValidationFormly.ts`.

## Ajouter un type

1. Créer le composant dans la catégorie appropriée.
2. L'exporter dans `index.ts`.
3. L'enregistrer dans `ValidationFormly.ts`.

## Types disponibles

| Type | Composant | Description |
|------|-----------|-------------|
| `email` | EmailformlyTypeComponent | Champ email |
| `password` | PasswordformlyTypeComponent | Champ mot de passe |
| `url` | ForgotPasswordFormlyTypeComponent | Champ URL |
| `file` | FormlyFieldFileComponent | Upload de fichier(s) avec FilePond |
| `selecte` | SelectOptionsComponent | Sélecteur d'options avec recherche |
| `datepick` | DatepickerFormlyComponent | Date |
| `daterange` | DateRangePickerFormlyComponent | Plage de dates |
| `button` | ButtonTypeComponent (`shared/button-type`) | Bouton d'action du formulaire |
| `button-type` | FormlyButtonTypeComponent | Bouton |
| `material-icon-select` | MaterialIconSelectComponent | Sélecteur d'icônes |
| `tailwind-color-select` | TailwindColorSelectComponent | Sélecteur de couleurs |
| `slide-toggle` | FormlySlideToggleComponent | Interrupteur |
| `quill-editor` | QuillEditorTypeComponent | Éditeur riche |
| `info-box` | InfoBoxTypeComponent | Encadré d'information |
| `custom-html` | CustomHtmlTypeComponent | HTML assaini |
| `repeat` | FormlyRepeatDocumentComponent | Répéteur |
| `custom-field` | FormlyRepeatCustomFieldComponent | Répéteur de champs |

## Le champ `file`

Deux modes :

- **multipart** (par défaut) : la valeur du contrôle est un `File` (ou `null`), ou un `File[]`
  avec `multiple: true`. Les fichiers sont envoyés en multipart avec l'entité
  (`FormDataBuilderService`).
- **stockage** (`props.storage.bucket` renseigné) : chaque fichier est téléversé aussitôt par le
  `StorageClient` (`/storage/v1`, propriétaire = l'utilisateur connecté, TUS au-delà de
  `resumableFrom`) et la valeur est une référence `StorageObjectRef`
  `{ bucket, path, name, size, type }` (ou un tableau avec `multiple: true`). Annuler un
  téléversement supprime l'objet ; une référence déjà présente dans la valeur (édition) est
  affichée et seulement retirée de la valeur si on l'enlève. Le chemin est
  `<folder>/<uuid>-<nom>`. Côté API, l'entité doit savoir consommer cette référence (voir
  `packages/storage/README.md`, « Références d'objets »).

| Prop | Rôle |
|------|------|
| `multiple` | Autorise plusieurs fichiers (dédoublonnage nom + taille) |
| `image` | Limite aux images sûres (SVG exclu) |
| `accept` / `acceptedFileTypes` | Types MIME acceptés (images + documents par défaut) |
| `maxFileSize` | Taille totale maximale en octets (non vérifiée si absente) |
| `storage` | `{ bucket, folder?, resumableFrom?, cacheControl? }` : active le mode stockage |
| `labelIdle` | Texte de la zone de dépôt |
| `maxWidth` | Largeur maximale CSS |
| `onChange` | Rappel appelé avec la nouvelle valeur |

```ts
{ key: 'photo', type: 'file', props: { label: 'Photo', image: true, maxFileSize: environment.max_file_size } }
{ key: 'files', type: 'file', props: { multiple: true, accept: environment.extensions_files } }
{ key: 'attachments', type: 'file', props: { multiple: true, storage: { bucket: 'documents', folder: `users/${userId}` } } }
```
