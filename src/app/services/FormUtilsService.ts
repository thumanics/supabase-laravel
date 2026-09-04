import { Injectable } from '@angular/core';
import { FormlyFieldConfig } from '@ngx-formly/core';

@Injectable({
  providedIn: 'root'
})
export class FormUtilsService {
  /**
   * Recherche un champ dans la configuration Formly par sa clé
   */
  findKeySelectField(
    fields: FormlyFieldConfig[],
    key: string
  ): FormlyFieldConfig | null {
    for (const field of fields) {
      if (field.key === key) {
        return field;
      }

      if (field.fieldGroup) {
        for (const groupField of field.fieldGroup) {
          if (groupField.key === key) {
            return groupField;
          }
        }
      }
    }
    return null;
  }

  /**
   * Configure les champs select pour les rôles et permissions
   */
  configureSelectFields(fields: FormlyFieldConfig[], data: any): void {
    const selectKeys = ['roles', 'permissions'];

    selectKeys.forEach((key) => {
      const field = this.findKeySelectField(fields, key);

      if (field && field.props) {
        const values = data[key];

        if (Array.isArray(values)) {
          // Configurer les options du select
          field.props.options = values.map((item: any) => ({
            label: item.display_name,
            value: item // Stocker l'objet complet comme valeur
          }));

          // S'assurer que c'est un select multiple
          field.props['multiple'] = true;

          // Configuration pour afficher correctement les options sélectionnées
          field.props['compareWith'] = (option: any, value: any) => {
            return option && value && option.name === value.name;
          };
        } else {
          console.error(`${key} n'est pas un tableau`);
        }

        field.type = 'select';
      }
    });
  }
}
