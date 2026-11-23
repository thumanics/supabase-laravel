import { schemaSnapshot } from './schema.fixtures';
import {
  CARD_HEADER,
  CARD_ROW,
  CARD_WIDTH,
  POSITIONS_KEY,
  cardHeight,
  compatibleTypes,
  layout,
  loadPositions,
  relationPath,
  relationsOf,
  savePositions
} from './schema.model';

describe('schema model', () => {
  const { tables, relations } = schemaSnapshot();

  afterEach(() => localStorage.removeItem(POSITIONS_KEY));

  it('lays the cards out on a grid and keeps the places chosen by hand', () => {
    const auto = layout(tables);

    // Three tables: two per row, the third one under the first.
    expect(auto['authors']).toEqual({ x: 0, y: 0 });
    expect(auto['notes'].x).toBeGreaterThan(CARD_WIDTH);
    expect(auto['users']).toEqual({ x: 0, y: cardHeight(tables[0]) + 40 });

    const placed = layout(tables, { notes: { x: 900, y: 300 }, gone: { x: 1, y: 1 } });
    expect(placed['notes']).toEqual({ x: 900, y: 300 });
    expect(placed['authors']).toEqual(auto['authors']);
    expect(placed['gone']).toBeUndefined();
  });

  it('draws a relation from the row of its column to the row of its target', () => {
    const positions = { notes: { x: 0, y: 0 }, authors: { x: 500, y: 100 }, users: { x: 0, y: 400 } };
    const path = relationPath(relations[0], tables, positions) as string;

    // notes.author_id is the 2nd row, authors.id the 1st: right edge of notes to left edge of authors.
    const y1 = CARD_HEADER + CARD_ROW + CARD_ROW / 2;
    const y2 = 100 + CARD_HEADER + CARD_ROW / 2;
    expect(path.startsWith(`M ${CARD_WIDTH} ${y1} C`)).toBeTrue();
    expect(path.endsWith(`500 ${y2}`)).toBeTrue();

    // The target on the left: the curve leaves by the left edge and enters by the right one.
    const mirrored = relationPath(relations[0], tables, { ...positions, notes: { x: 900, y: 0 } }) as string;
    expect(mirrored.startsWith(`M 900 ${y1} C`)).toBeTrue();
    expect(mirrored.endsWith(`${500 + CARD_WIDTH} ${y2}`)).toBeTrue();

    // Cards on top of each other: both ends on the right side.
    const stacked = relationPath(relations[1], tables, positions) as string;
    expect(stacked.startsWith(`M ${CARD_WIDTH} `)).toBeTrue();
    expect(stacked.endsWith(`${CARD_WIDTH} ${400 + CARD_HEADER + CARD_ROW / 2}`)).toBeTrue();
  });

  it('draws nothing for a relation whose end is not shown', () => {
    expect(relationPath({ ...relations[0], foreign_table: 'hidden' }, tables, layout(tables))).toBeNull();
  });

  it('keeps the positions in the browser and survives a broken or blocked storage', () => {
    savePositions({ notes: { x: 12, y: 34 } });
    expect(loadPositions()).toEqual({ notes: { x: 12, y: 34 } });

    localStorage.setItem(POSITIONS_KEY, '{"notes":{"x":"a"},"authors":{"x":1,"y":2},"users":null}');
    expect(loadPositions()).toEqual({ authors: { x: 1, y: 2 } });

    localStorage.setItem(POSITIONS_KEY, 'not json');
    expect(loadPositions()).toEqual({});

    spyOn(Storage.prototype, 'getItem').and.throwError('blocked');
    spyOn(Storage.prototype, 'setItem').and.throwError('blocked');
    expect(loadPositions()).toEqual({});
    expect(() => savePositions({ notes: { x: 1, y: 1 } })).not.toThrow();
  });

  it('only joins columns of the same type, text and varchar being one', () => {
    expect(compatibleTypes('bigint', 'bigint')).toBeTrue();
    expect(compatibleTypes('character varying(255)', 'text')).toBeTrue();
    expect(compatibleTypes('bigint', 'uuid')).toBeFalse();
    expect(compatibleTypes('integer', 'bigint')).toBeFalse();
  });

  it('finds the relations a column takes part in, on either side', () => {
    expect(relationsOf(relations, 'notes', 'author_id').map((relation) => relation.name)).toEqual(['notes_author_id_fkey']);
    expect(relationsOf(relations, 'authors', 'id').map((relation) => relation.name)).toEqual(['notes_author_id_fkey']);
    expect(relationsOf(relations, 'notes', 'body')).toEqual([]);
  });
});
