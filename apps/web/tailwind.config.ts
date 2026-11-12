import type { Config } from 'tailwindcss';
import defaultTheme from 'tailwindcss/defaultTheme';
import colors from 'tailwindcss/colors';
import addThemesPlugin, { VexThemes } from './src/@vex/tailwind/plugins/themes';
import addIconsPlugin from './src/@vex/tailwind/plugins/icons';
import chroma from 'chroma-js';
import { PluginUtils } from 'tailwindcss/types/config';
import addTypographyPlugin from '@tailwindcss/typography';

/**
 * Design tokens of the application (the validated mock-ups): white surfaces,
 * thin #E5E5E5 borders, #171717 text, #6B6B6B secondary text and a single
 * indigo accent (#4F46E5, the 600 shade of the primary palette below). The
 * dark set is the equivalent on a near-black surface.
 *
 * They feed, from this one place: the Tailwind utilities (bg-base,
 * bg-foreground, bg-app-bar, border, text-default, text-secondary…), the
 * --vex-* CSS variables and the Angular Material theme generated into
 * src/@vex/styles/_generated-themes.scss.
 */
export const tokens = {
  light: {
    surface: '#FFFFFF',
    surfaceMuted: '#FAFAFA',
    surfaceActive: '#EDEDED',
    border: '#E5E5E5',
    text: '#171717',
    textSecondary: '#6B6B6B'
  },
  dark: {
    surface: '#171717',
    surfaceMuted: '#1C1C1C',
    surfaceActive: '#2A2A2A',
    border: '#2E2E2E',
    text: '#EDEDED',
    textSecondary: '#A1A1A1'
  }
};

/** Flat surfaces: what used to be a drop shadow is a hairline. */
const hairline = '0 0 0 1px var(--vex-foreground-divider)';

export const themes: VexThemes = {
  default: {
    colors: {
      primary: {
        defaults: {
          lighter: '100',
          default: '600',
          darker: '700'
        },
        palette: {
          ...colors.indigo
        }
      },
      'on-primary': {
        palette: {
          '50': colors.black,
          '100': colors.black,
          '200': colors.black,
          '300': colors.black,
          '400': colors.black,
          '500': colors.white,
          '600': colors.white,
          '700': colors.white,
          '800': colors.white,
          '900': colors.white
        }
      },
      accent: {
        defaults: {
          lighter: '100',
          default: '500',
          darker: '700'
        },
        palette: {
          ...colors.amber
        }
      },
      'on-accent': {
        palette: {
          '50': colors.black,
          '100': colors.black,
          '200': colors.black,
          '300': colors.black,
          '400': colors.black,
          '500': colors.white,
          '600': colors.white,
          '700': colors.white,
          '800': colors.white,
          '900': colors.white
        }
      },
      warn: {
        defaults: {
          lighter: '100',
          default: '500',
          darker: '700'
        },
        palette: {
          ...colors.red
        }
      },
      'on-warn': {
        palette: {
          '50': colors.black,
          '100': colors.black,
          '200': colors.black,
          '300': colors.black,
          '400': colors.black,
          '500': colors.white,
          '600': colors.white,
          '700': colors.white,
          '800': colors.white,
          '900': colors.white
        }
      }
    },
    angularMaterial: {
      colors: {
        light: {
          foreground: {
            base: tokens.light.text,
            divider: tokens.light.border,
            dividers: tokens.light.border,
            disabled: colors.neutral['400'],
            'disabled-button': colors.neutral['400'],
            'disabled-text': colors.neutral['400'],
            elevation: colors.black,
            'hint-text': colors.neutral['500'],
            'secondary-text': tokens.light.textSecondary,
            icon: colors.neutral['600'],
            icons: colors.neutral['600'],
            text: tokens.light.text,
            'slider-min': colors.neutral['800'],
            'slider-off': colors.neutral['400'],
            'slider-off-active': colors.neutral['500']
          },
          background: {
            'status-bar': tokens.light.border,
            'app-bar': tokens.light.surfaceMuted,
            background: tokens.light.surface,
            hover: chroma(tokens.light.text).alpha(0.04).css(),
            card: tokens.light.surface,
            dialog: tokens.light.surface,
            'disabled-button': colors.neutral['100'],
            'raised-button': tokens.light.surface,
            'focused-button': tokens.light.surfaceActive,
            'selected-button': tokens.light.surfaceActive,
            'selected-disabled-button': colors.neutral['300'],
            'disabled-button-toggle': colors.neutral['100'],
            'unselected-chip': tokens.light.surfaceActive,
            'disabled-list-option': colors.neutral['100'],
            tooltip: tokens.light.text
          }
        },
        dark: {
          foreground: {
            base: colors.white,
            divider: tokens.dark.border,
            dividers: tokens.dark.border,
            disabled: colors.neutral['500'],
            'disabled-button': colors.neutral['600'],
            'disabled-text': colors.neutral['500'],
            elevation: colors.black,
            'hint-text': colors.neutral['500'],
            'secondary-text': tokens.dark.textSecondary,
            icon: colors.neutral['300'],
            icons: colors.neutral['300'],
            text: tokens.dark.text,
            'slider-min': colors.white,
            'slider-off': colors.neutral['600'],
            'slider-off-active': colors.neutral['500']
          },
          background: {
            'status-bar': colors.neutral['950'],
            'app-bar': tokens.dark.surfaceMuted,
            background: tokens.dark.surface,
            hover: chroma(colors.white).alpha(0.06).css(),
            card: tokens.dark.surface,
            dialog: tokens.dark.surfaceMuted,
            'disabled-button': chroma(colors.white).alpha(0.12).css(),
            'raised-button': tokens.dark.surface,
            'focused-button': chroma(colors.white).alpha(0.12).css(),
            'selected-button': tokens.dark.surfaceActive,
            'selected-disabled-button': colors.neutral['800'],
            'disabled-button-toggle': colors.black,
            'unselected-chip': tokens.dark.surfaceActive,
            'disabled-list-option': chroma(colors.white).alpha(0.12).css(),
            tooltip: colors.neutral['700']
          }
        }
      }
    }
  },
  /**
   * All themes inherit from the default theme
   * You can add your own theme here and overwrite any values or just edit the default theme
   */
  teal: {
    colors: {
      primary: {
        palette: {
          ...colors.teal
        }
      }
    }
  },
  green: {
    colors: {
      primary: {
        palette: {
          ...colors.green
        }
      }
    }
  },
  purple: {
    colors: {
      primary: {
        palette: {
          ...colors.purple
        }
      }
    }
  },
  red: {
    colors: {
      primary: {
        palette: {
          ...colors.red
        }
      }
    }
  },
  orange: {
    colors: {
      primary: {
        palette: {
          ...colors.orange
        }
      }
    }
  },
  /**
   * Apple: the system blue as primary colour, the light grey Apple surfaces
   * (#F5F5F7 page, white cards) and the Apple greys for text and hairlines.
   * Shapes (18px cards, pill buttons, iOS switches) and the shell are in
   * src/@vex/styles/partials/_theme-apple.scss.
   */
  apple: {
    colors: {
      primary: {
        palette: {
          '50': '#F0F7FF',
          '100': '#E0EFFF',
          '200': '#B8DBFF',
          '300': '#80BDFF',
          '400': '#3D97F5',
          '500': '#0A84FF',
          '600': '#0071E3',
          '700': '#0062C4',
          '800': '#00509E',
          '900': '#003D7A',
          '950': '#002754'
        }
      }
    },
    angularMaterial: {
      colors: {
        light: {
          foreground: {
            base: '#1D1D1F',
            divider: '#E5E5EA',
            dividers: '#E5E5EA',
            'hint-text': '#86868B',
            'secondary-text': '#6E6E73',
            icon: '#6E6E73',
            icons: '#6E6E73',
            text: '#1D1D1F'
          },
          background: {
            'status-bar': '#E5E5EA',
            'app-bar': '#FBFBFD',
            background: '#F5F5F7',
            hover: 'rgba(0, 0, 0, 0.04)',
            card: '#FFFFFF',
            dialog: '#FFFFFF',
            'raised-button': '#FFFFFF',
            'focused-button': '#E8E8ED',
            'selected-button': '#E8E8ED',
            'unselected-chip': '#E8E8ED'
          }
        }
      }
    }
  }
};

export default {
  content: ['./src/**/*.{html,ts}'],
  important: ':root',
  darkMode: ['class', '.dark'],
  theme: {
    screens: {
      sm: '600px',
      md: '960px',
      lg: '1280px',
      xl: '1440px'
    },
    extend: {
      colors: {
        current: 'currentColor',
        transparent: 'transparent'
      },
      backgroundColor: {
        base: 'rgb(var(--vex-background-background-rgb) / <alpha-value>)',
        foreground: 'rgb(var(--vex-background-card-rgb) / <alpha-value>)',
        'app-bar': 'rgb(var(--vex-background-app-bar-rgb) / <alpha-value>)',
        hover: 'var(--vex-background-hover)'
      },
      borderColor: {
        DEFAULT: 'var(--vex-foreground-divider)',
        divider: 'var(--vex-foreground-divider)'
      },
      borderRadius: {
        none: '0px',
        xs: 'calc(var(--vex-border-radius) * 0.25)',
        sm: 'calc(var(--vex-border-radius) * 0.5)',
        DEFAULT: 'var(--vex-border-radius)',
        md: 'calc(var(--vex-border-radius) * 1.25)',
        lg: 'calc(var(--vex-border-radius) * 1.5)',
        xl: 'calc(var(--vex-border-radius) * 1.75)',
        '2xl': 'calc(var(--vex-border-radius) * 2)',
        full: '9999px',
        button: 'var(--vex-button-border-radius)'
      },
      boxShadow: {
        sm: hairline,
        DEFAULT: hairline,
        md: hairline,
        lg: hairline,
        xl: hairline,
        '2xl': hairline,
        b: 'none'
      },
      fontFamily: {
        sans: ['"Inter var"', ...defaultTheme.fontFamily.sans],
        serif: ['Georgia', ...defaultTheme.fontFamily.serif],
        mono: ['Menlo', ...defaultTheme.fontFamily.mono]
      },
      fontSize: {
        '2xs': '0.625rem',
        // The base text size of the application is 13px.
        sm: ['0.8125rem', { lineHeight: '1.25rem' }]
      },
      textColor: ({ colors }: PluginUtils) => ({
        default: 'rgb(var(--vex-foreground-text-rgb) / <alpha-value>)',
        secondary:
          'rgb(var(--vex-foreground-secondary-text-rgb) / <alpha-value>)',
        hint: 'rgb(var(--vex-foreground-hint-text-rgb) / <alpha-value>)'
      }),
      minWidth: ({ theme }: PluginUtils) => ({
        ...theme('spacing')
      }),
      maxWidth: ({ theme }: PluginUtils) => ({
        ...theme('spacing'),
        '3xs': '16rem',
        '2xs': '18rem'
      }),
      minHeight: ({ theme }: PluginUtils) => ({
        ...theme('spacing')
      }),
      maxHeight: ({ theme }: PluginUtils) => ({
        ...theme('spacing')
      }),
      transitionDuration: {
        400: '400ms'
      },
      transitionTimingFunction: {
        'out-swift': 'cubic-bezier(0.25, 0.8, 0.25, 1)'
      }
    }
  },
  plugins: [
    addTypographyPlugin({
      target: 'modern'
    }),
    addThemesPlugin({ themes }),
    addIconsPlugin
  ],
  corePlugins: {
    container: false
  }
} satisfies Config;
