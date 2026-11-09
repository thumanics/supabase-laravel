import {
  Directive,
  ElementRef,
  OnChanges,
  OnInit,
  OnDestroy,
  inject,
  input
} from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Subject } from 'rxjs';
import { takeUntil } from 'rxjs/operators';
import { translationNotFoundMessage } from 'src/app/config/translation-config';

/**
 * A wrapper directive on top of the translate pipe as the inbuilt translate directive from ngx-translate is too verbose and buggy
 */
@Directive({
  standalone: true,
  selector: '[rxTranslate]'
})
export default class TranslateDirective
  implements OnChanges, OnInit, OnDestroy
{
  private readonly el = inject(ElementRef);
  private readonly translateService = inject(TranslateService);

  readonly rxTranslate = input.required<string>();
  readonly translateValues = input<{
    [key: string]: unknown;
  }>();

  private readonly directiveDestroyed = new Subject();

  ngOnInit(): void {
    this.translateService.onLangChange
      .pipe(takeUntil(this.directiveDestroyed))
      .subscribe(() => {
        this.getTranslation();
      });
    this.translateService.onTranslationChange
      .pipe(takeUntil(this.directiveDestroyed))
      .subscribe(() => {
        this.getTranslation();
      });
  }

  ngOnChanges(): void {
    this.getTranslation();
  }

  ngOnDestroy(): void {
    this.directiveDestroyed.next(null);
    this.directiveDestroyed.complete();
  }

  private getTranslation(): void {
    this.translateService
      .get(this.rxTranslate(), this.translateValues())
      .pipe(takeUntil(this.directiveDestroyed))
      .subscribe({
        next: (value) => {
          this.el.nativeElement.textContent = value;
        },
        error: () => `${translationNotFoundMessage}[${this.rxTranslate()}]`
      });
  }
}
