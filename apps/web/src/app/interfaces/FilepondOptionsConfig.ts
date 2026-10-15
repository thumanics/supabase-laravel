import { FilePondOptions } from "filepond";
import { environment } from "src/environments/environment";

// Sécurité : SVG exclu pour prévenir XSS (scripts embarqués dans <svg>)
const DISALLOWED_IMAGE_MIME_TYPES: ReadonlyArray<string> = ['image/svg+xml'];
const DISALLOWED_FILE_EXTENSIONS: ReadonlyArray<string> = ['.svg'];

const isAllowed = (type: string): boolean => {
  const lower = type.toLowerCase();
  if (DISALLOWED_IMAGE_MIME_TYPES.includes(lower)) return false;
  return !DISALLOWED_FILE_EXTENSIONS.some(ext => lower.endsWith(ext));
};

export const SAFE_IMAGE_TYPES: string[] = environment.extensions_image.filter(isAllowed);
export const SAFE_FILE_TYPES: string[] = environment.extensions_files.filter(isAllowed);

export const  FilepondOptionsConfig: FilePondOptions ={
    credits: false,
      allowMultiple: false,
      // Labels en français
      labelInvalidField: "Le champ contient des fichiers invalides",
      labelFileWaitingForSize: "Calcul de la taille...",
      labelFileSizeNotAvailable: "Taille non disponible",
      labelFileLoading: "Chargement...",
      labelFileLoadError: "Erreur lors du chargement",
      labelFileProcessing: "Téléversement...",
      labelFileProcessingComplete: "Téléversement terminé",
      labelFileProcessingAborted: "Téléversement annulé",
      labelFileProcessingError: "Erreur lors du téléversement",
      labelFileProcessingRevertError: "Erreur lors de l'annulation",
      labelFileRemoveError: "Erreur lors de la suppression",
      labelTapToCancel: "Cliquez pour annuler",
      labelTapToRetry: "Cliquez pour réessayer",
      labelTapToUndo: "Cliquez pour annuler",
      labelButtonRemoveItem: "Supprimer",
      labelButtonAbortItemLoad: "Annuler",
      labelButtonRetryItemLoad: "Réessayer",
      labelButtonAbortItemProcessing: "Annuler",
      labelButtonUndoItemProcessing: "Annuler",
      labelButtonRetryItemProcessing: "Réessayer",
      labelButtonProcessItem: "Téléverser",
      allowImageExifOrientation: true,
      allowImagePreview: true,
      acceptedFileTypes: [...SAFE_IMAGE_TYPES, ...SAFE_FILE_TYPES],
      imagePreviewMaxHeight: 150, // Taille de prévisualisation
      labelIdle: '',
};