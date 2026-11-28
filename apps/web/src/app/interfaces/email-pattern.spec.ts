import { FormControl, ValidatorFn } from '@angular/forms';
import { FormlyFieldConfig } from '@ngx-formly/core';
import { accountFormlyFields, forgotFormFomlyfields } from './User';
import { userFormlyFields } from '../models/user.model';

/**
 * Every e-mail field of the account forms accepts a valid address whatever
 * its case and the length of its top-level domain (`.agency`, `.online`):
 * the former pattern refused capitals and any extension of more than 4
 * letters.
 */
describe('e-mail fields', () => {
  function emailValidators(fields: FormlyFieldConfig[]): ValidatorFn[] {
    const found: ValidatorFn[] = [];
    const walk = (list: FormlyFieldConfig[] | undefined): void => {
      for (const field of list ?? []) {
        if (field.key === 'email') {
          const validation = (field.validators as { validation?: ValidatorFn[] } | undefined)?.validation ?? [];
          found.push(...validation.filter((v): v is ValidatorFn => typeof v === 'function'));
        }
        walk(field.fieldGroup);
      }
    };
    walk(fields);
    return found;
  }

  const sets: Record<string, FormlyFieldConfig[]> = {
    account: accountFormlyFields,
    forgot: forgotFormFomlyfields,
    user: userFormlyFields
  };

  for (const [name, fields] of Object.entries(sets)) {
    it(`${name}: accepts valid addresses and refuses broken ones`, () => {
      const validators = emailValidators(fields);
      expect(validators.length).toBeGreaterThan(0);

      for (const valid of ['admin@a.test', 'Jean.Dupont@Example.com', 'x@company.agency', 'a+b@sub.domain.online']) {
        for (const validator of validators) {
          expect(validator(new FormControl(valid))).withContext(`${name}: ${valid}`).toBeNull();
        }
      }

      for (const invalid of ['admin@test.a', 'no-at-sign.example.com', 'a@b']) {
        expect(validators.some(validator => validator(new FormControl(invalid)) !== null)).withContext(`${name}: ${invalid}`).toBeTrue();
      }
    });
  }
});
