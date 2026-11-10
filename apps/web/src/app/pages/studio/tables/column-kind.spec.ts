import {
  CellInputError,
  columnKind,
  formatCell,
  parseCellInput,
  toCsv
} from './column-kind';
import { restErrorMessage } from './rest-error-message';
import { column } from './studio-tables.fixtures';

function inputError(reason: CellInputError['reason']) {
  return (error: unknown): boolean =>
    error instanceof CellInputError && error.reason === reason;
}

describe('columnKind', () => {
  it('derives the cell kind from the PostgreSQL type', () => {
    expect(columnKind(column('a', 'int8'))).toBe('number');
    expect(columnKind(column('a', 'numeric'))).toBe('number');
    expect(columnKind(column('a', 'bool'))).toBe('bool');
    expect(columnKind(column('a', 'date'))).toBe('date');
    expect(columnKind(column('a', 'timestamptz'))).toBe('date');
    expect(columnKind(column('a', 'jsonb'))).toBe('json');
    expect(columnKind(column('a', 'varchar'))).toBe('text');
    expect(columnKind(column('a', 'uuid'))).toBe('text');
  });

  it('treats any array as JSON', () => {
    expect(columnKind(column('tags', 'text', { array: true }))).toBe('json');
    expect(columnKind(column('ids', 'int4', { array: true }))).toBe('json');
  });
});

describe('formatCell', () => {
  it('renders null as empty, objects as JSON and booleans as words', () => {
    expect(formatCell(null, 'text')).toBe('');
    expect(formatCell(undefined, 'number')).toBe('');
    expect(formatCell({ a: 1 }, 'json')).toBe('{"a":1}');
    expect(formatCell(['x'], 'text')).toBe('["x"]');
    expect(formatCell(false, 'bool')).toBe('false');
    expect(formatCell(42, 'number')).toBe('42');
  });
});

describe('parseCellInput', () => {
  const nullable = { nullable: true };
  const mandatory = { nullable: false };

  it('turns an empty input into null on a nullable column', () => {
    expect(parseCellInput('', 'number', nullable)).toBeNull();
    expect(parseCellInput('  ', 'text', nullable)).toBeNull();
  });

  it('keeps the empty string of a mandatory text column and refuses the others', () => {
    expect(parseCellInput('', 'text', mandatory)).toBe('');
    expect(() => parseCellInput('', 'number', mandatory)).toThrowMatching(
      inputError('required')
    );
  });

  it('parses numbers, booleans and JSON', () => {
    expect(parseCellInput('12.5', 'number', mandatory)).toBe(12.5);
    expect(parseCellInput('true', 'bool', mandatory)).toBeTrue();
    expect(parseCellInput('false', 'bool', mandatory)).toBeFalse();
    expect(parseCellInput('{"a":[1]}', 'json', mandatory)).toEqual({ a: [1] });
    expect(parseCellInput('2026-01-31', 'date', mandatory)).toBe('2026-01-31');
  });

  it('sends int8, numeric and money as typed, without rounding', () => {
    const int8 = { nullable: false, type: 'int8' };
    expect(parseCellInput('9007199254740993', 'number', int8)).toBe('9007199254740993');
    expect(
      parseCellInput(' 0.1234567890123456789 ', 'number', { nullable: false, type: 'numeric' })
    ).toBe('0.1234567890123456789');
    expect(parseCellInput('12', 'number', { nullable: false, type: 'int4' })).toBe(12);
    for (const text of ['0x10', '1e3', '12abc']) {
      expect(() => parseCellInput(text, 'number', int8)).toThrowMatching(
        inputError('number')
      );
    }
  });

  it('refuses a malformed number or JSON document', () => {
    expect(() => parseCellInput('12abc', 'number', mandatory)).toThrowMatching(
      inputError('number')
    );
    expect(() => parseCellInput('{a:1}', 'json', nullable)).toThrowMatching(
      inputError('json')
    );
  });
});

describe('toCsv', () => {
  it('neutralises the formulas of text cells, not the negative numbers', () => {
    const csv = toCsv(
      [
        { id: -1, name: '=HYPERLINK("http://x","y")' },
        { id: 2, name: '+33 1' },
        { id: 3, name: '@SUM(A1)' },
        { id: 4, name: '-2+3' }
      ],
      [
        { name: 'id', kind: 'number' },
        { name: 'name', kind: 'text' }
      ]
    );

    expect(csv).toBe(
      'id,name\r\n' +
        '-1,"\'=HYPERLINK(""http://x"",""y"")"\r\n' +
        "2,'+33 1\r\n" +
        "3,'@SUM(A1)\r\n" +
        "4,'-2+3\r\n"
    );
  });

  it('writes a header and one RFC 4180 line per row', () => {
    const csv = toCsv(
      [
        { id: 1, name: 'Ivoire, "CI"', meta: { a: 1 }, active: true },
        { id: 2, name: 'line\nbreak', meta: null, active: false }
      ],
      [
        { name: 'id', kind: 'number' },
        { name: 'name', kind: 'text' },
        { name: 'meta', kind: 'json' },
        { name: 'active', kind: 'bool' }
      ]
    );

    expect(csv).toBe(
      'id,name,meta,active\r\n' +
        '1,"Ivoire, ""CI""","{""a"":1}",true\r\n' +
        '2,"line\nbreak",,false\r\n'
    );
  });
});

describe('restErrorMessage', () => {
  const error = (code: string, message = 'boom') => ({
    code,
    message,
    details: null,
    hint: null
  });

  it('gives a policy refusal its own wording', () => {
    expect(restErrorMessage(error('42501'), 403).key).toBe(
      'studio_tables.errors.policy_denied'
    );
    expect(restErrorMessage(null, 403).key).toBe(
      'studio_tables.errors.policy_denied'
    );
  });

  it('tells an expired session and an unreachable server apart', () => {
    expect(restErrorMessage(null, 401).key).toBe(
      'studio_tables.errors.unauthenticated'
    );
    expect(restErrorMessage(null, 0).key).toBe('studio_tables.errors.network');
  });

  it('shows the message and code of any other API error', () => {
    expect(restErrorMessage(error('23505', 'duplicate key'), 409)).toEqual({
      key: 'studio_tables.errors.api',
      params: { message: 'duplicate key', code: '23505' }
    });
    expect(restErrorMessage(null, 500).key).toBe('studio_tables.errors.generic');
  });
});
