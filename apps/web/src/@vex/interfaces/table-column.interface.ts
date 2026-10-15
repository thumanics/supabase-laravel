export interface TableColumn<T> {
  label: string;
  property: string;
  type: 'text' | 'image' | 'badge' | 'progress' | 'checkbox' | 'button' | 'icon' | 'color' | 'disable' | 'date' | 'file';
  icon?: string;
  visible?: boolean;
  cssClasses?: string[];
  formatter?: (value: string | number | boolean | string[] | object | null, row?: T) => string | number | boolean;
  sortable?: boolean;
  /**
   * `badge` columns only. Maps a raw cell value to the Tailwind classes of its
   * pill, so a screen owns the meaning of its states without the shared table
   * knowing anything about them. Falls back to a neutral pill.
   */
  badgeClasses?: { [value: string]: string };
  /**
   * `badge` columns only. Maps a raw cell value to a translation key; without
   * it the raw value is displayed (and still passed through `translate`).
   */
  badgeLabels?: { [value: string]: string };
}
