import { User } from '../interfaces/User';
import { Permissions } from '../interfaces/Permissions';
import { Logs } from '../interfaces/Activity-logs';
import { Role } from '../models/role.model';
import { GenericApiService } from '../services/generic-api.service';
import { Document } from '../interfaces/Document';
import { Menu } from '../interfaces/Menu';

export class Utils {
  constructor() {}
  static formatFileSize(octets: number, decimals: number = 2): string {
    if (octets === 0) return '0 Bytes';

    const k = 1024;
    const dm = decimals < 0 ? 0 : decimals;
    const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(octets) / Math.log(k));

    return parseFloat((octets / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
  }

  // Endpoints that use GET-based search instead of Orion POST /search
  private static readonly GET_SEARCH_ENDPOINTS = [
    'users/actifs',
    'users/trashed',
    'users/bloques'
  ];

  static createDataService<
    Tmodel = User | Role | Logs | Permissions | Document | Menu
  >(type: string, genericApi: GenericApiService) {
    // Check if this endpoint uses GET-based search
    const useGetSearch = this.GET_SEARCH_ENDPOINTS.includes(type);

    return {
      getAll: (page = 1, perPage = 5, filters = {}) =>
        genericApi.getAll<Tmodel>(type, page, perPage, filters),
      search: (term: string, filters = {}, page = 1, perPage = 15) =>
        useGetSearch
          ? genericApi.searchViaGet<Tmodel>(type, term, page, perPage, filters)
          : genericApi.search<Tmodel>(type, term, filters, page, perPage)
    };
  }
}
