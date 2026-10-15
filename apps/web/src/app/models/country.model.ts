// country.model.ts

export interface Country {
    id?: number;
    country_code?: string;
    country_name?: string;
    image_url?: string;
    dial_code?: string;
}

export interface CountryModel {
    id?: number;
    user_id?: number;
    country_code?: string;
    country_name?: string;
    image_url?: string;
    dial_code?: string;
}
