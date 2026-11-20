import { Routes } from '@angular/router';
import { unsavedChangesGuard } from './unsaved-changes.guard';

/**
 * Studio › Modèles d'e-mails (`/index/studio/email-templates`). The parent
 * route in `app.routes.ts` carries the admin guard.
 */
export const emailTemplatesRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./email-templates.component').then((m) => m.EmailTemplatesComponent)
  },
  {
    path: ':key/:locale',
    canDeactivate: [unsavedChangesGuard],
    loadComponent: () => import('./email-template-editor.component').then((m) => m.EmailTemplateEditorComponent)
  }
];

export default emailTemplatesRoutes;
