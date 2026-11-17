import { RestRequest } from '../data-client/rest-types';
import { evaluateLocalQuery, parseLocalQuery } from './local-query';

const request = (query: string, headers: Record<string, string> = {}, method: RestRequest['method'] = 'GET'): RestRequest => ({
  method,
  table: 'categories',
  query,
  headers
});

const rows: Record<string, unknown>[] = [
  { id: 3, name: 'Cherry', rank: 2, active: true, note: null },
  { id: 1, name: 'Apple', rank: 1, active: true, note: 'x' },
  { id: 2, name: 'Banana', rank: 2, active: false, note: null },
  { id: 4, name: 'Date, "dried"', rank: 3, active: true, note: 'y' }
];

const run = (query: string, headers: Record<string, string> = {}) => {
  const parsed = parseLocalQuery(request(query, headers));
  expect(parsed).not.toBeNull();
  return evaluateLocalQuery(rows, parsed!, 'id');
};

describe('local query evaluator', () => {
  it('returns every row in key order for a plain select', () => {
    expect(run('select=*')!.data.map((r) => r['id'])).toEqual([1, 2, 3, 4]);
    expect(run('')!.data.length).toBe(4);
  });

  it('projects the columns asked for', () => {
    expect(run('select=id,name&id=eq.1')!.data).toEqual([{ id: 1, name: 'Apple' }]);
  });

  it('filters on equality, with numbers, text and booleans', () => {
    expect(run('rank=eq.2')!.data.map((r) => r['id'])).toEqual([2, 3]);
    expect(run('name=eq.Apple')!.data.map((r) => r['id'])).toEqual([1]);
    expect(run('active=eq.false')!.data.map((r) => r['id'])).toEqual([2]);
  });

  it('compares with gt, gte, lt, lte and neq', () => {
    expect(run('rank=gt.1')!.data.map((r) => r['id'])).toEqual([2, 3, 4]);
    expect(run('rank=gte.3')!.data.map((r) => r['id'])).toEqual([4]);
    expect(run('rank=lt.2')!.data.map((r) => r['id'])).toEqual([1]);
    expect(run('rank=lte.2')!.data.map((r) => r['id'])).toEqual([1, 2, 3]);
    expect(run('rank=neq.2')!.data.map((r) => r['id'])).toEqual([1, 4]);
    // 10 > 9 as numbers, not as text.
    const ten = evaluateLocalQuery([{ id: 1, n: 10 }, { id: 2, n: 9 }], parseLocalQuery(request('n=gt.9'))!, 'id');
    expect(ten!.data.map((r) => r['id'])).toEqual([1]);
  });

  it('never matches NULL in a comparison, and answers is.null', () => {
    expect(run('note=neq.x')!.data.map((r) => r['id'])).toEqual([4]);
    expect(run('note=is.null')!.data.map((r) => r['id'])).toEqual([2, 3]);
    expect(run('active=is.true')!.data.map((r) => r['id'])).toEqual([1, 3, 4]);
  });

  it('reads in lists, quoted items included', () => {
    expect(run('id=in.(1,3)')!.data.map((r) => r['id'])).toEqual([1, 3]);
    expect(run('name=in.("Date, \\"dried\\"",Apple)')!.data.map((r) => r['id'])).toEqual([1, 4]);
    expect(run('id=in.()')!.data).toEqual([]);
  });

  it('combines filters with AND, repeated columns included', () => {
    expect(run('rank=gte.2&rank=lte.2&active=eq.true')!.data.map((r) => r['id'])).toEqual([3]);
  });

  it('orders by plain columns with the key as the last tie-break', () => {
    expect(run('order=rank.desc,name.asc')!.data.map((r) => r['id'])).toEqual([4, 2, 3, 1]);
    expect(run('order=rank.asc')!.data.map((r) => r['id'])).toEqual([1, 2, 3, 4]);
  });

  it('places NULLs like PostgreSQL unless told otherwise', () => {
    expect(run('order=note.asc')!.data.map((r) => r['note'])).toEqual(['x', 'y', null, null]);
    expect(run('order=note.desc')!.data.map((r) => r['note'])).toEqual([null, null, 'y', 'x']);
    expect(run('order=note.asc.nullsfirst')!.data.map((r) => r['note'])).toEqual([null, null, 'x', 'y']);
  });

  it('applies limit and offset after the filters, and counts before them', () => {
    const answer = run('active=eq.true&limit=1&offset=1', { Prefer: 'count=exact' })!;
    expect(answer.data.map((r) => r['id'])).toEqual([3]);
    expect(answer.count).toBe(3);
    expect(run('limit=2')!.count).toBeNull();
  });

  it('decodes the query string', () => {
    expect(run('name=eq.' + encodeURIComponent('Date, "dried"'))!.data.map((r) => r['id'])).toEqual([4]);
  });

  describe('what it refuses (the caller falls back to the per-query copy)', () => {
    const refused = [
      'select=id,roles(name)',
      'select=id,n:name',
      'select=meta->a',
      'or=(id.eq.1,id.eq.2)',
      'and=(id.eq.1)',
      'name=like.A*',
      'name=ilike.a*',
      'id=not.eq.1',
      'order=name.sideways',
      'limit=abc',
      'id=in.1,2',
      'active=is.maybe',
      'id',
      'a.b=eq.1'
    ];
    for (const query of refused) {
      it(`refuses ${query}`, () => {
        expect(parseLocalQuery(request(query))).toBeNull();
      });
    }

    it('refuses what is not a plain GET', () => {
      expect(parseLocalQuery(request('', {}, 'HEAD'))).toBeNull();
      expect(parseLocalQuery(request('', {}, 'POST'))).toBeNull();
      expect(parseLocalQuery(request('', { Range: '0-9' }))).toBeNull();
      expect(parseLocalQuery(request('', { Accept: 'application/vnd.pgrst.object+json' }))).toBeNull();
    });

    it('refuses a column the rows do not have', () => {
      const parsed = parseLocalQuery(request('nope=eq.1'))!;
      expect(evaluateLocalQuery(rows, parsed, 'id')).toBeNull();
      expect(evaluateLocalQuery(rows, parseLocalQuery(request('order=nope'))!, 'id')).toBeNull();
    });
  });

  it('answers an empty table without looking at columns', () => {
    expect(evaluateLocalQuery([], parseLocalQuery(request('name=eq.a'))!, 'id')).toEqual({ data: [], count: null });
  });
});
