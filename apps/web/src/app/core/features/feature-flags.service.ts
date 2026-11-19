import { Injectable, inject } from '@angular/core';
import { SettingsService } from 'src/app/services/settings.service';

/**
 * The platform bricks (GraphQL, realtime, storage, chat...) an administrator
 * turned on or off in Studio › Modules de la plateforme, as `GET /api/settings`
 * lists the ones the CURRENT caller may use (`features`: a brick reserved to
 * the administrators, state `admins`, is listed for them only). Not the runtime modules
 * (`core/modules`). An API that does not send the list (older one) leaves
 * everything on: the API answers 404 for a brick that is off anyway.
 */
@Injectable({ providedIn: 'root' })
export class FeatureFlagsService {
  private readonly settings = inject(SettingsService);

  isEnabled(feature: string): boolean {
    const enabled = this.settings.setting?.features;
    return !Array.isArray(enabled) || enabled.includes(feature);
  }

  /** Called by the screen after a change, so that links and guards follow at once. */
  adopt(enabled: string[], states?: Record<string, string>): void {
    const current = this.settings.setting;
    if (current) {
      this.settings.setting = { ...current, features: enabled, ...(states ? { feature_states: states } : {}) };
    }
  }
}
