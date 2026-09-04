import { FormlyFieldConfig } from '@ngx-formly/core';
import { Country } from 'src/app/models/country.model';
import {
  ASSET_STATUSES,
  ASSET_TYPES,
  CURRENCIES,
  assetStatusLabel,
  assetTypeLabel
} from './assets.constants';
import { Portfolio } from './assets.models';

const TWO_COLS = 'grid grid-cols-1 sm:grid-cols-2 gap-x-4';

function currencyOptions(): { value: string; label: string }[] {
  return CURRENCIES.map((code) => ({ value: code, label: code }));
}

function typeOptions(): { value: string; label: string }[] {
  return ASSET_TYPES.map((type) => ({
    value: type,
    label: assetTypeLabel(type)
  }));
}

function statusOptions(): { value: string; label: string }[] {
  return ASSET_STATUSES.map((status) => ({
    value: status,
    label: assetStatusLabel(status)
  }));
}

/** Formly schema of the portfolio create/edit dialog. */
export function portfolioFormlyFields(): FormlyFieldConfig[] {
  return [
    {
      key: 'name',
      type: 'input',
      props: {
        translate: true,
        label: 'assets.portfolios.form.name',
        placeholder: 'assets.portfolios.form.name_placeholder',
        required: true,
        minLength: 2,
        maxLength: 120
      },
      validation: {
        messages: {
          required: 'assets.validation.required',
          minlength: 'assets.validation.too_short',
          maxlength: 'assets.validation.too_long'
        }
      }
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'manager',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.portfolios.form.manager',
            placeholder: 'assets.portfolios.form.manager_placeholder',
            maxLength: 120
          }
        },
        {
          key: 'currency',
          type: 'select',
          props: {
            translate: true,
            label: 'assets.portfolios.form.currency',
            description: 'assets.portfolios.form.currency_hint',
            required: true,
            options: currencyOptions()
          },
          validation: {
            messages: { required: 'assets.validation.required' }
          }
        }
      ]
    },
    {
      key: 'description',
      type: 'textarea',
      props: {
        translate: true,
        label: 'assets.portfolios.form.description',
        placeholder: 'assets.portfolios.form.description_placeholder',
        rows: 3,
        maxLength: 1000
      }
    },
    {
      key: 'is_active',
      type: 'slide-toggle',
      defaultValue: true,
      props: {
        label: 'assets.portfolios.form.is_active'
      }
    }
  ];
}

/** Formly schema of the asset create/edit dialog. */
export function assetFormlyFields(
  portfolios: Portfolio[],
  countries: Country[]
): FormlyFieldConfig[] {
  return [
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'portfolio_id',
          type: 'select',
          props: {
            translate: true,
            label: 'assets.list.form.portfolio_id',
            required: true,
            options: portfolios.map((portfolio) => ({
              value: portfolio.id,
              label: portfolio.name
            }))
          },
          validation: {
            messages: { required: 'assets.validation.required' }
          }
        },
        {
          key: 'name',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.name',
            placeholder: 'assets.list.form.name_placeholder',
            required: true,
            minLength: 2,
            maxLength: 150
          },
          validation: {
            messages: {
              required: 'assets.validation.required',
              minlength: 'assets.validation.too_short',
              maxlength: 'assets.validation.too_long'
            }
          }
        }
      ]
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'reference',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.reference',
            placeholder: 'assets.list.form.reference_placeholder',
            maxLength: 80
          }
        },
        {
          key: 'operator',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.operator',
            placeholder: 'assets.list.form.operator_placeholder',
            maxLength: 150
          }
        }
      ]
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'type',
          type: 'select',
          props: {
            translate: true,
            label: 'assets.list.form.type',
            required: true,
            options: typeOptions()
          },
          validation: {
            messages: { required: 'assets.validation.required' }
          }
        },
        {
          key: 'status',
          type: 'select',
          props: {
            translate: true,
            label: 'assets.list.form.status',
            required: true,
            options: statusOptions()
          },
          validation: {
            messages: { required: 'assets.validation.required' }
          }
        }
      ]
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'country_id',
          type: 'select',
          props: {
            translate: true,
            label: 'assets.list.form.country_id',
            options: countries
              .filter((country) => country.id !== undefined)
              .map((country) => ({
                value: country.id as number,
                label: country.country_name ?? country.country_code ?? ''
              }))
          }
        },
        {
          key: 'site',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.site',
            placeholder: 'assets.list.form.site_placeholder',
            maxLength: 190
          }
        }
      ]
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'latitude',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.latitude',
            description: 'assets.list.form.latitude_hint',
            type: 'number',
            min: -90,
            max: 90,
            step: 0.000001
          },
          validation: {
            messages: {
              min: 'assets.validation.latitude_range',
              max: 'assets.validation.latitude_range'
            }
          }
        },
        {
          key: 'longitude',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.longitude',
            description: 'assets.list.form.longitude_hint',
            type: 'number',
            min: -180,
            max: 180,
            step: 0.000001
          },
          validation: {
            messages: {
              min: 'assets.validation.longitude_range',
              max: 'assets.validation.longitude_range'
            }
          }
        }
      ]
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'capacity_value',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.capacity_value',
            type: 'number',
            min: 0,
            step: 0.01
          }
        },
        {
          key: 'commissioned_at',
          type: 'datepick',
          props: {
            translate: true,
            label: 'assets.list.form.commissioned_at',
            placeholder: 'assets.list.form.commissioned_at_placeholder'
          }
        }
      ]
    },
    {
      key: 'capacity_unit_inherited',
      type: 'slide-toggle',
      defaultValue: true,
      props: {
        label: 'assets.list.form.capacity_unit_inherited'
      }
    },
    {
      key: 'capacity_unit',
      type: 'input',
      props: {
        translate: true,
        label: 'assets.list.form.capacity_unit',
        placeholder: 'assets.list.form.capacity_unit_placeholder',
        description: 'assets.list.form.capacity_unit_hint',
        maxLength: 20
      },
      expressions: {
        hide: (field) => !!field.model?.['capacity_unit_inherited']
      }
    },
    {
      fieldGroupClassName: TWO_COLS,
      fieldGroup: [
        {
          key: 'expected_annual_production',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.expected_annual_production',
            description: 'assets.list.form.expected_annual_production_hint',
            type: 'number',
            min: 0,
            step: 0.01
          }
        },
        {
          key: 'expected_annual_revenue',
          type: 'input',
          props: {
            translate: true,
            label: 'assets.list.form.expected_annual_revenue',
            description: 'assets.list.form.expected_annual_revenue_hint',
            type: 'number',
            min: 0,
            step: 0.01
          }
        }
      ]
    },
    {
      key: 'currency_inherited',
      type: 'slide-toggle',
      defaultValue: true,
      props: {
        label: 'assets.list.form.currency_inherited'
      }
    },
    {
      key: 'currency',
      type: 'select',
      props: {
        translate: true,
        label: 'assets.list.form.currency',
        description: 'assets.list.form.currency_hint',
        options: currencyOptions()
      },
      expressions: {
        hide: (field) => !!field.model?.['currency_inherited']
      }
    },
    {
      key: 'notes',
      type: 'textarea',
      props: {
        translate: true,
        label: 'assets.list.form.notes',
        placeholder: 'assets.list.form.notes_placeholder',
        rows: 3,
        maxLength: 2000
      }
    }
  ];
}
