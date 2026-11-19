import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectChange, MatSelectModule } from '@angular/material/select';
import { MatButtonModule } from '@angular/material/button';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { FeaturesService, RoleMenu, RolePreview } from './features.service';

/**
 * Studio › Modules de la plateforme › "Ce que voit chaque rôle": read-only.
 * Pick a role; the screen shows which bricks it reaches, the sidebar it gets
 * by category (the list `/api/user-menus` returns for that role) and what is
 * hidden from it, with the reason (brick off, administrators only, role not
 * allowed).
 */
@Component({
  selector: 'vex-role-preview',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatFormFieldModule, MatIconModule, MatProgressBarModule, MatSelectModule, TranslateModule],
  templateUrl: './role-preview.component.html'
})
export class RolePreviewComponent implements OnInit {
  private readonly api = inject(FeaturesService);
  private readonly translate = inject(TranslateService);

  readonly loading = signal(true);
  readonly loadError = signal<OpsError | null>(null);
  readonly preview = signal<RolePreview | null>(null);
  readonly role = signal<string | null>(null);

  /** The sidebar by category, with the entries themselves. */
  readonly groups = computed(() => {
    const preview = this.preview();
    if (!preview) {
      return [];
    }
    const bySlug = new Map(preview.menus.map((menu) => [menu.slug, menu]));
    return preview.groups.map((group) => ({
      slug: group.category?.slug ?? null,
      label: group.category ? this.categoryLabel(group.category.slug, group.category.name) : this.translate.instant('studio_features.preview.no_category'),
      menus: group.slugs.map((slug) => bySlug.get(slug)).filter((menu): menu is RoleMenu => menu !== undefined)
    }));
  });

  ngOnInit(): void {
    void this.load();
  }

  async load(role?: string): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.preview(role);
    this.loading.set(false);
    this.loadError.set(error);
    if (data) {
      this.preview.set(data);
      this.role.set(data.role);
    }
  }

  pick(change: MatSelectChange): void {
    void this.load(change.value as string);
  }

  nameOf(key: string): string {
    return this.translate.instant(`studio_features.bricks.${key}.name`);
  }

  /** The label of a sidebar entry: translated when the i18n files know its slug, as stored otherwise. */
  menuLabel(menu: RoleMenu): string {
    const key = `menu.${menu.slug}`;
    const label = this.translate.instant(key);
    return label === key ? menu.name : label;
  }

  /** Name of the brick a hidden menu entry belongs to (or the entry itself). */
  hiddenLabel(kind: 'brick' | 'menu', key: string, brick: string | null): string {
    if (kind === 'brick') {
      return this.nameOf(key);
    }
    const label = this.translate.instant(`menu.${key}`);
    const entry = label === `menu.${key}` ? key : label;
    return brick ? `${entry} (${this.nameOf(brick)})` : entry;
  }

  private categoryLabel(slug: string, name: string): string {
    const key = `menu_category.${slug}`;
    const label = this.translate.instant(key);
    return label === key ? name : label;
  }
}
