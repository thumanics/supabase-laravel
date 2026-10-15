import { FormlyFieldConfig } from '@ngx-formly/core';
import { TranslateService } from '@ngx-translate/core';
import { UserModel } from '../models/user.model';
import { SettingModel } from './setting';
import { UserCreateUpdateModel } from './User';
import { LanguageModel } from '../models/language.model';
import { CountryModel } from '../models/country.model';

export interface ShowCardInformation {
  title: string;
  icon: string;
  description: string;
  model: any;
  type?: string
  form: FormlyFieldConfig[];
  editing?: boolean; // Ajoutez cette ligne
  isLoading?: boolean;
  isExpanded?: boolean; 
}
  export const userModelCard: UserCreateUpdateModel = {
    first_name: '',
    last_name: '',
    email: '',
    roles: [],
    birthday: '',
    phone: '',
    permissions: [],
    photo: '',
    languages: [],
    
  };

  export const  settingModelCard: SettingModel = {
    site_name: '',
    site_logo: '',
    site_description: '',
    site_subtitle: '',
    site_active: false,
    site_web: ''
  };



  export const profileSettingsCardInformation: ShowCardInformation = {
    title: 'card.profile.title',
    icon: 'person',
    description: 'card.profile.description',
    type: 'user',
    model: userModelCard,
    form: [],
};

export const appSettingsCardInformation: ShowCardInformation = {
    title: 'card.settings.title',
    icon: 'settings',
    description: 'card.settings.description',
    type: 'setting',
    model: settingModelCard,
    form: []
};



// `title` and `description` on the passed config are expected to be i18n keys.
export function createCardInfo(
  translate: TranslateService,
  config: ShowCardInformation
): ShowCardInformation {
  return {
    ...config,
    title: translate.instant(config.title),
    description: translate.instant(config.description)
  };
}


