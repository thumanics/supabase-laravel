import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, inject } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatOptionModule } from '@angular/material/core';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatRadioModule } from '@angular/material/radio';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { FieldType, FieldTypeConfig, FormlyModule } from '@ngx-formly/core';
import { TranslateModule } from '@ngx-translate/core';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger60ms } from '@vex/animations/stagger.animation';
import { CountryCode, parsePhoneNumberFromString, PhoneNumber } from 'libphonenumber-js';
import { MatSelectSearchModule } from 'mat-select-search';
import { Country } from 'src/app/models/country.model';
import { AuthService } from 'src/app/services/auth-service';
import { BehaviorSubject, filter } from 'rxjs';

interface ValidationMessages {
  phone?: string;
}

@Component({
    selector: 'vex-select-options',
    changeDetection: ChangeDetectionStrategy.OnPush,
    animations: [stagger60ms, fadeInUp400ms],
    imports: [
        MatFormFieldModule,
        MatInputModule,
        MatIconModule,
        ReactiveFormsModule,
        FormlyModule,
        MatButtonModule,
        MatSelectModule,
        MatOptionModule,
        MatDatepickerModule,
        MatRadioModule,
        MatSlideToggleModule,
        MatCheckboxModule,
        MatSelectSearchModule,
        TranslateModule
    ],
    templateUrl: './select-options.component.html',
    styleUrl: './select-options.component.scss'
})
export class SelectOptionsComponent extends FieldType<FieldTypeConfig> implements OnInit {
  private readonly authservice = inject(AuthService);
  private readonly cdr = inject(ChangeDetectorRef);

  /**
   * Phone field: the national number typed by the user. The Formly control
   * receives the E.164 form (`+33612345678`), as the former ngx-mat-intl-tel-input
   * widget did (dropped with Angular 19: it relied on Material mixins removed in v19).
   */
  phoneControl = new FormControl('');
  /** Phone field: the country giving the dial code. */
  phoneCountryCtrl = new FormControl<Country | null>(null);
  // Countries with a dial code, preferred ones first: the list the phone
  // select filters from (filteredPhoneCountries keeps that order).
  private phoneCountries: Country[] = [];
  filteredPhoneCountries: Country[] = [];

  countryCtrl = new FormControl();
  filteredCountries: Country[] = [];
  userCountry: Country | null = null;
  countriesAsRecords: Record<string, string>[] = [];
  /** Preferred dial codes (the first one is the default; the user's country is put first when known). */
  preferredCountries: string[] = ['fr', 'us', 'gb'];
  allCountries: Country[] = [];

  private readonly countriesSource = new BehaviorSubject<Country[]>([]);

  private loadCountries(): void {
    this.authservice.getAllCountry().subscribe({
      next: (response) => {
        this.countriesSource.next(response.data as Country[]);
      },
      error: (error) => console.error('Failed to load countries', error)
    });
  }

ngOnInit() {
  this.loadCountries();
  this.countriesSource.asObservable().pipe(
      filter(countries => !!countries)
    ).subscribe(countries => {
      this.allCountries = countries;

      this.filteredCountries = [...this.allCountries];
      this.countriesAsRecords = this.getCountriesAsRecords();
      // Country fields only: run on the phone field it wrote a Country object
      // into the phone control, which the phone parser then choked on
      // ("TypeError: A text for parsing must be a string").
      if (!this.isPhoneField()) {
        this.initializeCountries();
      }
      this.initializePhoneField();
      this.cdr.markForCheck();
    });

    // Initialisation séparée pour le champ téléphone
    if (this.isPhoneField()) {
      this.initializePhoneControl();
    }
}
 private initializePhoneControl() {
    // Initial value: only a phone number (string) can be parsed.
    const phone = this.field.model?.phone;
    if (typeof phone === 'string' && phone.trim() !== '') {
      this.phoneControl.setValue(phone, { emitEvent: false });
    } else if (phone && typeof phone !== 'string') {
      this.formControl.setValue('');
    }

    // Default dial code: the user's country when known, else the first of the
    // preferred countries.
    const userCountryCode = this.field.model?.available_countries?.[0]?.country_code
      ?? this.field.model?.country?.country_code;
    if (typeof userCountryCode === 'string' && userCountryCode) {
      const code = userCountryCode.toLowerCase();
      this.preferredCountries = [code, ...this.preferredCountries.filter((c) => c !== code)];
    }

    // Synchronisation avec le formControl parent
    this.phoneControl.valueChanges.subscribe(() => this.onPhoneNumberChange());
    this.phoneCountryCtrl.valueChanges.subscribe(() => this.onPhoneNumberChange());
  }

  /** Recomputes the E.164 value from the dial code and the national number. */
  private onPhoneNumberChange(): void {
    const raw = (this.phoneControl.value ?? '').trim();
    if (!raw) {
      this.phoneControl.setErrors(null);
      this.formControl.setValue('');
      return;
    }
    const parsed = this.parsePhone(raw);
    this.phoneControl.setErrors(parsed?.isValid() ? null : { validatePhoneNumber: true });
    this.formControl.setValue(parsed?.number ?? raw);
  }

  private parsePhone(raw: string): PhoneNumber | undefined {
    const iso = this.phoneCountryCtrl.value?.country_code?.toUpperCase() as CountryCode | undefined;
    try {
      return parsePhoneNumberFromString(raw, iso);
    } catch {
      return undefined;
    }
  }

  private findCountryByIso(iso: string | undefined): Country | undefined {
    if (!iso) return undefined;
    return this.allCountries.find((c) => c.country_code?.toLowerCase() === iso.toLowerCase());
  }


  initializeCountries() {
    if (!this.allCountries.length) return;

    // 1. Vérifier la valeur existante du formControl
    if (this.formControl.value) {
      const found = this.findMatchingCountry(this.formControl.value);
      if (found) {
        this.setCountry(found);
        return;
      }
    }

    // 2. Vérifier available_countries dans le modèle
    if (this.field.model?.available_countries?.length) {
      const available = this.field.model.available_countries[0];
      const found = this.findMatchingCountry(available);
      if (found) {
        this.setCountry(found);
        return;
      }
    }

    // 3. Fallback: premier pays seulement si nécessaire
    if (!this.formControl.value) {
      this.setCountry(this.allCountries[0]);
    }
  }

  private findMatchingCountry(countryData: any): Country | undefined {
    if (!countryData || !this.allCountries.length) return undefined;

    return this.allCountries.find(country =>
      (country.id && countryData.id && country.id === countryData.id) ||
      (country.country_code && countryData.country_code &&
       country.country_code.toLowerCase() === countryData.country_code.toLowerCase())
    );
  }

  private setCountry(country: Country) {
    this.userCountry = country;
    this.countryCtrl.setValue(country, { emitEvent: false });
    if (!this.formControl.value) {
      // Must emit: Formly copies a control value into the model only on
      // valueChanges. With emitEvent:false the pre-selected country was shown
      // but never reached the model, so a user who kept the default country
      // submitted an empty value (e.g. 422 "selected_country" on /register).
      this.formControl.setValue(country);
    }
  }

  /**
   * Phone field, once the countries are known: preferred countries first in
   * the list, and the selected country read from the stored E.164 number when
   * there is one (its national part then fills the input), else the first
   * preferred country.
   */
  initializePhoneField() {
    if (!this.isPhoneField() || !this.allCountries.length) return;

    const withDialCode = this.allCountries.filter((c) => c.country_code && c.dial_code);
    const preferred = this.preferredCountries
      .map((iso) => withDialCode.find((c) => c.country_code?.toLowerCase() === iso))
      .filter((c): c is Country => !!c);
    this.phoneCountries = [
      ...preferred,
      ...withDialCode.filter((c) => !preferred.includes(c))
    ];
    this.filteredPhoneCountries = [...this.phoneCountries];

    const parsed = this.parsePhone(this.phoneControl.value ?? '');
    const fromNumber = this.findCountryByIso(parsed?.country);
    if (parsed && fromNumber) {
      this.phoneControl.setValue(parsed.nationalNumber, { emitEvent: false });
    }
    const initial = fromNumber
      ?? this.findCountryByIso(this.preferredCountries[0])
      ?? this.filteredPhoneCountries[0]
      ?? null;
    this.phoneCountryCtrl.setValue(initial, { emitEvent: false });
  }

  getCountriesAsRecords(): Record<string, string>[] {
    return this.allCountries.map(country => ({
      id: country.id?.toString() || '',
      country_name: country.country_name || '',
      country_code: country.country_code || '',
      dial_code: country.dial_code || '',
      image_url: country.image_url || ''
    }));
  }

  onCountriesFiltered(filteredRecords: Record<string, string>[]) {
    const filteredIds = new Set(filteredRecords.map(record => record['id']));
    this.filteredCountries = this.allCountries.filter(c =>
      filteredIds.has(c.id?.toString() as string)
    );
    this.cdr.markForCheck();
  }

  onPhoneCountriesFiltered(filteredRecords: Record<string, string>[]) {
    const filteredIds = new Set(filteredRecords.map(record => record['id']));
    this.filteredPhoneCountries = this.phoneCountries.filter(c =>
      filteredIds.has(c.id?.toString() as string)
    );
    this.cdr.markForCheck();
  }

  onCountrySelected(selectedCountry: Country) {
    if (selectedCountry) {
      this.formControl.setValue(selectedCountry);
      this.userCountry = selectedCountry;
      this.cdr.markForCheck();
    }
  }

  get phoneErrorMessage(): string {
    return (this.field.validation?.messages as ValidationMessages)?.phone || 'Numéro invalide';
  }

  isCountryField(): boolean {
    return this.field.key === 'available_countries' || this.field.key === 'country';
  }

  isPhoneField(): boolean {
    return this.field.key === 'phone';
  }

  compareCountries(a: Country, b: Country): boolean {
    return a?.id === b?.id;
  }

  get showError() {
    return this.formControl?.invalid && (this.formControl.dirty || this.formControl.touched);
  }
}
