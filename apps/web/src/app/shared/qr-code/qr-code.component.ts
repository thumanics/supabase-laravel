import {
  ChangeDetectionStrategy,
  Component,
  Input,
  computed,
  signal,
  input
} from '@angular/core';
import { encodeQr, qrToSvgPath, QrErrorCorrection } from './qr-code';

const QUIET_ZONE = 4;

/**
 * Renders a string (e.g. an `otpauth://` URI) as an inline SVG QR code,
 * without any library (see ./qr-code.ts). Black on white whatever the theme:
 * authenticator apps need the contrast.
 */
@Component({
  selector: 'vex-qr-code',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (qr(); as code) {
      <svg
        xmlns="http://www.w3.org/2000/svg"
        role="img"
        shape-rendering="crispEdges"
        [attr.aria-label]="label()"
        [attr.viewBox]="'0 0 ' + code.extent + ' ' + code.extent"
        [attr.width]="sizePx()"
        [attr.height]="sizePx()">
        <rect width="100%" height="100%" fill="#ffffff" />
        <path [attr.d]="code.path" fill="#000000" />
      </svg>
    }
  `
})
export class QrCodeComponent {
  readonly label = input('QR code');
  readonly sizePx = input(192);

  @Input({ required: true }) set value(value: string) {
    this.text.set(value ?? '');
  }

  @Input() set errorCorrection(level: QrErrorCorrection) {
    this.level.set(level);
  }

  private readonly text = signal('');
  private readonly level = signal<QrErrorCorrection>('M');

  readonly qr = computed(() => {
    const value = this.text();
    if (!value) {
      return null;
    }
    try {
      const code = encodeQr(value, this.level());
      return {
        extent: code.size + 2 * QUIET_ZONE,
        path: qrToSvgPath(code, QUIET_ZONE)
      };
    } catch {
      return null;
    }
  });
}
