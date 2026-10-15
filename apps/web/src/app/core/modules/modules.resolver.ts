import { inject } from '@angular/core';
import { ResolveFn } from '@angular/router';

import { ModuleDefinition } from './module.model';
import { ModuleRegistryService } from './module-registry.service';

/**
 * Warms the runtime-module manifest as part of the `/index` resolver chain,
 * right next to `menusResolver`: by the time any authenticated screen renders,
 * `ModuleRegistryService` has its snapshot (or `[]` — it never rejects).
 */
export const modulesResolver: ResolveFn<ModuleDefinition[]> = () =>
  inject(ModuleRegistryService).load();
