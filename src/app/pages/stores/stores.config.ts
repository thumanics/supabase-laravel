import { ModuleConfig } from 'src/app/core/auto-generator/interfaces/module-config.interface';
import { Authority } from 'src/static-data/authority.constants';

export interface Store {
  id?: string;
  name: string;
  description?: string;
  // Add other store properties as needed
}

export const STORES_CONFIG: ModuleConfig<Store> = {
  moduleName: 'stores',
  enabled: true,
  resourceType: 'stores',
  displayName: 'Stores',
  displayNameSingular: 'Store',

  identifierField: 'id',
  identifierType: 'string',

  route: {
    path: 'stores',
    permissions: [Authority.ADMIN],
    resolver: false,
    resolverKey: 'storesData'
  },

  form: {
    fields: [], // TODO: Define formly fields for stores
    width: '900px'
  },

  actions: {
    create: { enabled: true },
    edit: { enabled: true },
    delete: { enabled: true },
    deleteAll: { enabled: false },
    show: { enabled: false },
    search: { enabled: true },
    export: { enabled: false }
  },

  data: {
    useFormData: false,
    optimisticUpdate: false,
    optimisticDelete: false,
    autoRefresh: true,
    useGenericApi: true
  },

  table: {
    defaultPageSize: 10,
    sortable: true,
    filterable: true,
    selectable: false
  },

  notifications: {
    duration: 3000,
    messages: {
      createSuccess: 'Store created successfully!',
      updateSuccess: 'Store updated successfully!',
      deleteSuccess: 'Store deleted successfully!',
      deleteAllSuccess: 'Stores deleted successfully!',
      createError: 'Error creating store.',
      updateError: 'Error updating store.',
      deleteError: 'Error deleting store.'
    }
  },

  dialogs: {
    // TODO: Add custom dialog components if needed
  }
};
