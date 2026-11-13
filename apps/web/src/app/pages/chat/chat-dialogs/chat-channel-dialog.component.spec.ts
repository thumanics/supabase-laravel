import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../../studio/ops/ops-http';
import { ChatApiService } from '../chat-api.service';
import { ChatChannel } from '../chat.models';
import { channel } from '../chat.testing';
import { CHANNEL_NAME_PATTERN, ChatChannelDialogComponent } from './chat-channel-dialog.component';

describe('ChatChannelDialogComponent', () => {
  let fixture: ComponentFixture<ChatChannelDialogComponent>;
  let root: HTMLElement;
  let api: jasmine.SpyObj<ChatApiService>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<ChatChannelDialogComponent, ChatChannel>>;

  const byTestId = <T extends HTMLElement>(testId: string): T => root.querySelector(`[data-testid="${testId}"]`) as T;
  const fill = (testId: string, value: string): void => {
    const input = byTestId<HTMLInputElement>(testId);
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  const submit = async (): Promise<void> => {
    byTestId<HTMLButtonElement>('channel-submit').click();
    // The click starts a chain of promises: let it run to its end.
    await new Promise((resolve) => setTimeout(resolve));
    await fixture.whenStable();
    fixture.detectChanges();
  };
  const mount = async (data: ChatChannel | null): Promise<void> => {
    await TestBed.configureTestingModule({
      imports: [ChatChannelDialogComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: ChatApiService, useValue: api },
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: MAT_DIALOG_DATA, useValue: data }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(ChatChannelDialogComponent);
    root = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
  };

  beforeEach(() => {
    api = jasmine.createSpyObj<ChatApiService>('ChatApiService', ['createChannel', 'updateChannel']);
    dialogRef = jasmine.createSpyObj<MatDialogRef<ChatChannelDialogComponent, ChatChannel>>('MatDialogRef', ['close']);
  });

  it('accepts the names the API accepts', () => {
    expect(CHANNEL_NAME_PATTERN.test('Projet Alpha_2.0-b')).toBeTrue();
    expect(CHANNEL_NAME_PATTERN.test('équipe produit')).toBeTrue();
    expect(CHANNEL_NAME_PATTERN.test('<script>')).toBeFalse();
    expect(CHANNEL_NAME_PATTERN.test(' leading')).toBeFalse();
  });

  it('creates a channel and closes with it', async () => {
    await mount(null);
    api.createChannel.and.resolveTo({ data: channel({ id: 'c7', name: 'launch' }), error: null });

    expect(byTestId<HTMLButtonElement>('channel-submit').disabled).toBeTrue();
    fill('channel-name', '#bad');
    expect(byTestId<HTMLButtonElement>('channel-submit').disabled).toBeTrue();

    fill('channel-name', 'launch ');
    fill('channel-topic', '  ');
    await submit();

    expect(api.createChannel).toHaveBeenCalledWith({ name: 'launch', type: 'public', topic: null });
    expect(dialogRef.close).toHaveBeenCalledWith(channel({ id: 'c7', name: 'launch' }));
  });

  it('shows the refusal of the API and stays open', async () => {
    await mount(null);
    api.createChannel.and.resolveTo({
      data: null,
      error: new OpsError('The given data was invalid.', 422, 'validation_failed', { name: ['This channel name is already taken.'] })
    });

    fill('channel-name', 'general');
    await submit();

    expect(byTestId('channel-error').textContent).toContain('This channel name is already taken.');
    expect(dialogRef.close).not.toHaveBeenCalled();
  });

  it('edits the channel it was opened with', async () => {
    await mount(channel({ id: 'c1', name: 'general', type: 'private', topic: 'Daily' }));
    api.updateChannel.and.resolveTo({ data: channel({ id: 'c1', name: 'general', type: 'private', topic: 'Weekly' }), error: null });

    expect(byTestId<HTMLInputElement>('channel-name').value).toBe('general');
    fill('channel-topic', 'Weekly');
    await submit();

    expect(api.updateChannel).toHaveBeenCalledWith('c1', { name: 'general', type: 'private', topic: 'Weekly', avatar_path: null });
    expect(dialogRef.close).toHaveBeenCalled();
  });
});
