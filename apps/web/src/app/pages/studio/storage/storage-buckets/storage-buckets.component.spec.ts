import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter } from '@angular/router';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { Bucket } from 'src/app/core/storage-client';
import { formatBytes } from '../file-size.pipe';
import { StorageExplorerService } from '../storage-explorer.service';
import { StorageBucketsComponent } from './storage-buckets.component';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

describe('StorageBucketsComponent', () => {
  let fixture: ComponentFixture<StorageBucketsComponent>;
  let component: StorageBucketsComponent;
  let explorer: StorageExplorerService;
  let dialog: jasmine.SpyObj<MatDialog>;

  const bucket = (id: string, isPublic = false): Bucket =>
    ({
      id,
      name: id,
      public: isPublic,
      allow_member_uploads: false,
      file_size_limit: 1536,
      allowed_mime_types: ['image/*'],
      created_at: '2026-01-01T00:00:00Z',
      updated_at: '2026-01-01T00:00:00Z'
    }) as Bucket;

  beforeEach(async () => {
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);

    await TestBed.configureTestingModule({
      imports: [StorageBucketsComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),importProvidersFrom(TranslateModule.forRoot()), provideRouter([])]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    explorer = TestBed.inject(StorageExplorerService);
    spyOn(explorer, 'listBuckets').and.resolveTo({
      data: [bucket('avatars', true), bucket('docs')],
      error: null
    });

    fixture = TestBed.createComponent(StorageBucketsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('lists the buckets and filters them by name', () => {
    expect(component.rows().map((row) => row.id)).toEqual(['avatars', 'docs']);
    expect(fixture.nativeElement.textContent).toContain('1.5 KB');

    component.filterCtrl.setValue('DOC');
    expect(component.rows().map((row) => row.id)).toEqual(['docs']);
  });

  it('deletes a bucket only after confirmation', async () => {
    const remove = spyOn(explorer, 'deleteBucket').and.resolveTo({
      data: { message: 'Successfully deleted' },
      error: null
    });

    dialog.open.and.returnValue({ afterClosed: () => of(false) } as never);
    await component.remove(bucket('docs'));
    expect(remove).not.toHaveBeenCalled();

    dialog.open.and.returnValue({ afterClosed: () => of(true) } as never);
    await component.remove(bucket('docs'));
    expect(remove).toHaveBeenCalledOnceWith('docs');
  });

  it('empties a bucket only after confirmation', async () => {
    const empty = spyOn(explorer, 'emptyBucket').and.resolveTo({
      data: { message: 'Successfully emptied' },
      error: null
    });

    dialog.open.and.returnValue({ afterClosed: () => of(undefined) } as never);
    await component.empty(bucket('docs'));
    expect(empty).not.toHaveBeenCalled();

    dialog.open.and.returnValue({ afterClosed: () => of(true) } as never);
    await component.empty(bucket('docs'));
    expect(empty).toHaveBeenCalledOnceWith('docs');
  });

  it('formats sizes', () => {
    expect(formatBytes(null)).toBe('—');
    expect(formatBytes(512)).toBe('512 B');
    expect(formatBytes(5 * 1024 * 1024)).toBe('5.0 MB');
    expect(formatBytes(20 * 1024 * 1024)).toBe('20 MB');
  });
});
