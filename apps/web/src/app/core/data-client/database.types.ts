/**
 * Types of the Data API (/rest/v1), generated from apps/api/config/rest.php
 * and the PostgreSQL schema by packages/rest. Do not edit: from apps/api, run
 *   php artisan rest:openapi --types=../web/src/app/core/data-client/database.types.ts
 * after a migration or a change of the exposed tables (CI checks it).
 *
 * `Insert` and `Update` list the mass-assignable columns, plus the primary
 * key even when the model does not mass-assign it: there it only serves
 * upserts (`upsert()`, Prefer: resolution) to find the existing row, and a
 * plain insert or an update ignores it (comment on the property).
 *
 * Shape of `supabase gen types typescript`
 * (https://supabase.com/docs/guides/api/rest/generating-types).
 */

export type Json =
  | string
  | number
  | boolean
  | null
  | { [key: string]: Json | undefined }
  | Json[];

export type Database = {
  public: {
    Tables: {
      categories: {
        Row: {
          created_at: string | null;
          icon: string | null;
          id: number;
          name: string;
          navigation_type: string;
          order: number;
          position_reference_id: number | null;
          position_type: string | null;
          slug: string;
          updated_at: string | null;
        };
        Insert: {
          icon?: string | null;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          name: string;
          navigation_type?: string;
          order?: number;
          position_reference_id?: number | null;
          position_type?: string | null;
          slug: string;
        };
        Update: {
          icon?: string | null;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          name?: string;
          navigation_type?: string;
          order?: number;
          position_reference_id?: number | null;
          position_type?: string | null;
          slug?: string;
        };
        Relationships: [];
      };
      countries: {
        Row: {
          calling_code: string | null;
          country_code: string;
          country_name: string;
          created_at: string | null;
          dial_code: string;
          id: number;
          image_url: string;
          updated_at: string | null;
        };
        Insert: {
          calling_code?: string | null;
          country_code: string;
          country_name: string;
          dial_code: string;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          image_url: string;
        };
        Update: {
          calling_code?: string | null;
          country_code?: string;
          country_name?: string;
          dial_code?: string;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          image_url?: string;
        };
        Relationships: [];
      };
      menus: {
        Row: {
          category_id: number;
          color: string;
          created_at: string | null;
          description: Json | null;
          disable: number;
          icon: string;
          id: number;
          name: string;
          order: number;
          roles: Json;
          route: string;
          slug: string | null;
          updated_at: string | null;
        };
        Insert: {
          category_id?: number;
          color: string;
          description?: Json | null;
          disable?: number;
          icon: string;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          name: string;
          order?: number;
          roles: Json;
          route: string;
          slug?: string | null;
        };
        Update: {
          category_id?: number;
          color?: string;
          description?: Json | null;
          disable?: number;
          icon?: string;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          name?: string;
          order?: number;
          roles?: Json;
          route?: string;
          slug?: string | null;
        };
        Relationships: [];
      };
      modules: {
        Row: {
          actions: Json;
          category_id: number | null;
          color: string;
          created_at: string | null;
          created_by: number | null;
          data_source: string;
          deleted_at: string | null;
          description: string | null;
          fields: Json;
          icon: string;
          id: number;
          is_enabled: boolean;
          label: string;
          label_singular: string;
          menu_order: number;
          page_size: number;
          resource: string | null;
          roles: Json;
          slug: string;
          updated_at: string | null;
        };
        Insert: {
          actions: Json;
          category_id?: number | null;
          color?: string;
          created_by?: number | null;
          data_source?: string;
          description?: string | null;
          fields: Json;
          icon?: string;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          is_enabled?: boolean;
          label: string;
          label_singular: string;
          menu_order?: number;
          page_size?: number;
          resource?: string | null;
          roles: Json;
          slug: string;
        };
        Update: {
          actions?: Json;
          category_id?: number | null;
          color?: string;
          created_by?: number | null;
          data_source?: string;
          description?: string | null;
          fields?: Json;
          icon?: string;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          is_enabled?: boolean;
          label?: string;
          label_singular?: string;
          menu_order?: number;
          page_size?: number;
          resource?: string | null;
          roles?: Json;
          slug?: string;
        };
        Relationships: [];
      };
      permissions: {
        Row: {
          created_at: string | null;
          guard_name: string;
          id: number;
          name: string;
          updated_at: string | null;
        };
        Insert: {
          created_at?: string | null;
          guard_name: string;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          name: string;
          updated_at?: string | null;
        };
        Update: {
          created_at?: string | null;
          guard_name?: string;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          name?: string;
          updated_at?: string | null;
        };
        Relationships: [];
      };
      roles: {
        Row: {
          created_at: string | null;
          display_name: string | null;
          guard_name: string;
          id: number;
          name: string;
          updated_at: string | null;
        };
        Insert: {
          display_name?: string | null;
          guard_name: string;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          name: string;
        };
        Update: {
          display_name?: string | null;
          guard_name?: string;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          name?: string;
        };
        Relationships: [];
      };
      users: {
        Row: {
          banned_until: string | null;
          birthday: string | null;
          confirmed: boolean | null;
          country_id: number | null;
          created_at: string | null;
          deleted_at: string | null;
          email: string | null;
          email_verified_at: string | null;
          first_name: string;
          id: number;
          invited_at: string | null;
          invited_by: number | null;
          is_anonymous: boolean;
          is_blocked: boolean;
          last_name: string;
          otp_enabled: boolean;
          otp_status_auth: boolean;
          phone: string | null;
          phone_verified_at: string | null;
          photo: string | null;
          session_expiration: number;
          session_normal: number;
          session_user_second: number;
          slug: string | null;
          updated_at: string | null;
          uuid: string | null;
        };
        Insert: {
          birthday?: string | null;
          confirmed?: boolean | null;
          email?: string | null;
          first_name: string;
          /** Upsert key only: not mass-assignable, a plain insert ignores it. */
          id?: number;
          last_name: string;
          password?: string | null;
          phone?: string | null;
          photo?: string | null;
          slug?: string | null;
          uuid?: string | null;
        };
        Update: {
          birthday?: string | null;
          confirmed?: boolean | null;
          email?: string | null;
          first_name?: string;
          /** Not mass-assignable: an update ignores it. */
          id?: number;
          last_name?: string;
          password?: string | null;
          phone?: string | null;
          photo?: string | null;
          slug?: string | null;
          uuid?: string | null;
        };
        Relationships: [];
      };
    };
    Views: { [_ in never]: never };
    Functions: { [_ in never]: never };
    Enums: { [_ in never]: never };
    CompositeTypes: { [_ in never]: never };
  };
};

type PublicSchema = Database['public'];

export type TableName = keyof PublicSchema['Tables'];

export type Tables<T extends TableName> = PublicSchema['Tables'][T]['Row'];

export type TablesInsert<T extends TableName> =
  PublicSchema['Tables'][T]['Insert'];

export type TablesUpdate<T extends TableName> =
  PublicSchema['Tables'][T]['Update'];
