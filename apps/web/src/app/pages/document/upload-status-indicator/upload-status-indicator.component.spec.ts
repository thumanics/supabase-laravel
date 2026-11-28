import { TestBed } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { UploadStatusIndicatorComponent } from './upload-status-indicator.component';
import { UploadStatusService } from 'src/app/services/upload-status.service';

/**
 * A document row that already holds its files is done, even when the
 * realtime "job finished" event never came: the status leaves "waiting" (the
 * table hides the row's actions while an upload is in progress).
 */
describe('UploadStatusIndicatorComponent', () => {
  function render(documentId: number, processed: boolean): UploadStatusService {
    TestBed.configureTestingModule({ imports: [UploadStatusIndicatorComponent, TranslateModule.forRoot()] });
    const service = TestBed.inject(UploadStatusService);
    service.startUpload(`doc-${documentId}`, documentId);

    const fixture = TestBed.createComponent(UploadStatusIndicatorComponent);
    fixture.componentRef.setInput('documentId', documentId);
    fixture.componentRef.setInput('processed', processed);
    fixture.detectChanges();

    return service;
  }

  afterEach(() => localStorage.removeItem('resurex_upload_statuses'));

  it('completes the upload of a row that holds its files', () => {
    const service = render(41, true);

    expect(service.isUploadInProgress('doc-41')).toBeFalse();
  });

  it('keeps waiting while the row has no file yet', () => {
    const service = render(42, false);

    expect(service.isUploadInProgress('doc-42')).toBeTrue();
  });
});
