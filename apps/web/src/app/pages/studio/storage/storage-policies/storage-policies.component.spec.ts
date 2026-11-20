import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { TranslateModule } from '@ngx-translate/core';
import { BehaviorSubject } from 'rxjs';
import { StorageError, StoragePolicy } from 'src/app/core/storage-client';
import { StorageExplorerService } from '../storage-explorer.service';
import { StoragePoliciesComponent } from './storage-policies.component';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

describe('StoragePoliciesComponent', () => {
  let fixture: ComponentFixture<StoragePoliciesComponent>;
  let component: StoragePoliciesComponent;
  let explorer: StorageExplorerService;
  const query = new BehaviorSubject(convertToParamMap({}));

  const policy = (name: string, using: string | null): StoragePolicy => ({
    table: 'storage_objects',
    name,
    command: 'select',
    permissive: true,
    roles: ['authenticated'],
    using,
    with_check: null
  });

  beforeEach(async () => {
    query.next(convertToParamMap({}));

    await TestBed.configureTestingModule({
      imports: [StoragePoliciesComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideRouter([]),
        { provide: ActivatedRoute, useValue: { queryParamMap: query.asObservable() } }
      ]
    }).compileComponents();

    explorer = TestBed.inject(StorageExplorerService);
  });

  const create = async (): Promise<void> => {
    fixture = TestBed.createComponent(StoragePoliciesComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };

  it('shows the RLS state of the tables and every policy', async () => {
    spyOn(explorer, 'listPolicies').and.resolveTo({
      data: {
        tables: [{ name: 'storage_objects', rls_enabled: true, rls_forced: false }],
        policies: [policy('own', 'owner_id = auth.uid()'), policy('avatars', "bucket_id = 'avatars'")]
      },
      error: null
    });

    await create();

    expect(component.rows().map((row) => row.name)).toEqual(['own', 'avatars']);
    expect(fixture.nativeElement.textContent).toContain('storage_objects');
    expect(fixture.nativeElement.textContent).toContain('owner_id = auth.uid()');
  });

  it('keeps the policies naming the bucket of the query string and the generic ones', async () => {
    spyOn(explorer, 'listPolicies').and.resolveTo({
      data: {
        tables: [],
        policies: [
          policy('own', 'owner_id = auth.uid()'),
          policy('avatars', "bucket_id = 'avatars'"),
          policy('docs', "bucket_id = 'docs'")
        ]
      },
      error: null
    });
    query.next(convertToParamMap({ bucket: 'avatars' }));

    await create();

    expect(component.rows().map((row) => row.name)).toEqual(['own', 'avatars']);
    expect(component.rows().map((row) => component.isGeneric(row))).toEqual([true, false]);
    expect(fixture.nativeElement.querySelectorAll('[data-testid="all-buckets"]').length).toBe(1);
  });

  it('never shows "no policy" for a bucket governed by generic policies only', async () => {
    spyOn(explorer, 'listPolicies').and.resolveTo({
      data: { tables: [], policies: [policy('own', 'owner_id = auth.uid()')] },
      error: null
    });
    query.next(convertToParamMap({ bucket: 'docs' }));

    await create();

    expect(component.rows().map((row) => row.name)).toEqual(['own']);
  });

  it('shows the refusal of the API to a non-administrator', async () => {
    spyOn(explorer, 'listPolicies').and.resolveTo({
      data: null,
      error: new StorageError('Only storage administrators', 403, 'unauthorized')
    });

    await create();

    expect(component.error()).toContain('unauthorized');
    expect(component.rows()).toEqual([]);
  });
});
