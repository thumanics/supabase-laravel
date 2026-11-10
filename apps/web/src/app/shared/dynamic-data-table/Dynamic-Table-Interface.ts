export interface PaginationConfig {
  current_page: number;
  per_page: number;
  total: number;
}
// Interface pour les événements d'action
export interface ActionEvent<T> {
  action: string;
  row?: T; // Rendre la ligne optionnelle
  rows?: T[];
}

/**
 * An entry a screen adds to the row menu of the shared table: clicking it
 * emits `{ action, row }` like the built-in entries.
 */
export interface RowAction {
  action: string;
  icon: string;
  /** Translation key. */
  label: string;
}