#!/usr/bin/env node
/**
 * Checks that the translation files of src/assets/i18n agree with each other:
 *   - every key exists in every language,
 *   - no value is empty,
 *   - a key carries the same {{param}} placeholders in every language.
 *
 * No dependency: `node scripts/check-i18n.mjs` (or `npm run i18n:check`).
 * Exits with 1 and lists the problems when one of the rules is broken.
 */
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const LANGUAGES = ['fr', 'en', 'pt'];
const dir = join(dirname(fileURLToPath(import.meta.url)), '..', 'src', 'assets', 'i18n');

/** Flattens nested objects into "a.b.c" keys. */
function flatten(node, prefix, out) {
  for (const [key, value] of Object.entries(node)) {
    const path = prefix ? `${prefix}.${key}` : key;
    if (value !== null && typeof value === 'object' && !Array.isArray(value)) {
      flatten(value, path, out);
    } else {
      out.set(path, value);
    }
  }
  return out;
}

const params = (value) =>
  [...new Set(String(value).match(/\{\{\s*[\w.]+\s*\}\}/g) ?? [])]
    .map((p) => p.replace(/\s/g, ''))
    .sort()
    .join(' ');

const errors = [];
const files = new Map();

for (const lang of LANGUAGES) {
  const file = join(dir, `${lang}.json`);
  try {
    files.set(lang, flatten(JSON.parse(readFileSync(file, 'utf8')), '', new Map()));
  } catch (error) {
    errors.push(`${lang}.json: unreadable (${error.message})`);
  }
}

if (errors.length === 0) {
  const allKeys = new Set([...files.values()].flatMap((entries) => [...entries.keys()]));

  for (const key of [...allKeys].sort()) {
    const missing = LANGUAGES.filter((lang) => !files.get(lang).has(key));
    if (missing.length > 0) {
      errors.push(`${key}: missing in ${missing.join(', ')}`);
      continue;
    }

    for (const lang of LANGUAGES) {
      const value = files.get(lang).get(key);
      if (typeof value !== 'string' || value.trim() === '') {
        errors.push(`${key}: empty or non-text value in ${lang}`);
      }
    }

    const reference = params(files.get(LANGUAGES[0]).get(key));
    for (const lang of LANGUAGES.slice(1)) {
      const found = params(files.get(lang).get(key));
      if (found !== reference) {
        errors.push(
          `${key}: parameters differ (${LANGUAGES[0]}: "${reference || 'none'}", ${lang}: "${found || 'none'}")`
        );
      }
    }
  }
}

if (errors.length > 0) {
  console.error(`i18n check failed (${errors.length} problem(s)):`);
  for (const error of errors) console.error(`  - ${error}`);
  process.exit(1);
}

console.log(`i18n check passed: ${files.get(LANGUAGES[0]).size} keys in ${LANGUAGES.join(', ')}.`);
