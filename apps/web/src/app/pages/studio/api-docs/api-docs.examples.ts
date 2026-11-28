import { ApiDocColumn, ApiDocResource } from './api-docs.service';

export interface ApiDocExample {
  id: string;
  code: string;
}

const NUMBERS = ['int2', 'int4', 'int8', 'integer', 'smallint', 'bigint', 'numeric', 'float4', 'float8', 'real', 'double precision'];

/** A plausible value of a column's type, as a literal. */
export function sampleValue(type: string | null | undefined): string {
  const t = (type ?? '').toLowerCase().replace(/\(.*\)/, '');
  if (t.endsWith('[]')) {
    return '[]';
  }
  if (NUMBERS.includes(t)) {
    return '1';
  }
  if (t === 'bool' || t === 'boolean') {
    return 'true';
  }
  if (t === 'json' || t === 'jsonb') {
    return '{}';
  }
  if (t === 'uuid') {
    return '"00000000-0000-0000-0000-000000000000"';
  }
  if (t.startsWith('timestamp')) {
    return '"2026-01-01T00:00:00Z"';
  }
  if (t === 'date') {
    return '"2026-01-01"';
  }
  return '"value"';
}

function jsObject(columns: Partial<ApiDocColumn>[]): string {
  if (columns.length === 0) {
    return '{}';
  }
  return `{\n${columns.map((column) => `    ${column.name}: ${sampleValue(column.type)}`).join(',\n')}\n  }`;
}

function jsonBody(columns: Partial<ApiDocColumn>[]): string {
  return `{${columns.map((column) => `"${column.name}": ${sampleValue(column.type)}`).join(', ')}}`;
}

/**
 * The columns an example writes: the required ones, else the first writable
 * one (a table with only optional columns still gets a meaningful body).
 */
function writtenColumns(resource: ApiDocResource): Partial<ApiDocColumn>[] {
  const writable = resource.columns.filter((column) => column.writable);
  const required = writable.filter((column) => column.required);
  return required.length > 0 ? required : writable.slice(0, 1);
}

/**
 * Ready-to-copy examples of one resource: supabase-js calls and curl
 * commands with the `apikey` header, for the URL of the installation.
 */
export function buildExamples(resource: ApiDocResource, restUrl: string): ApiDocExample[] {
  const headers = '  -H "apikey: <API_KEY>" \\\n  -H "Authorization: Bearer <API_KEY>"';
  const name = resource.name;

  if (resource.kind === 'rpc') {
    const args = (resource.arguments ?? []).filter((argument) => argument.required);
    const params = args.length > 0 ? `, ${jsObject(args.map((argument) => ({ name: argument.name, type: argument.type ?? '' })))}` : '';
    const json = `{${args.map((argument) => `"${argument.name}": ${sampleValue(argument.type)}`).join(', ')}}`;

    return [
      { id: 'js-rpc', code: `const { data, error } = await supabase.rpc('${name}'${params})` },
      { id: 'curl-rpc', code: `curl -X POST '${restUrl}/rpc/${name}' \\\n${headers} \\\n  -H "Content-Type: application/json" \\\n  -d '${json}'` }
    ];
  }

  const operations = resource.operations ?? [];
  const key = resource.primary_key?.[0] ?? resource.columns[0]?.name ?? 'id';
  const written = writtenColumns(resource);
  const examples: ApiDocExample[] = [];

  if (operations.includes('select')) {
    examples.push(
      { id: 'js-select', code: `const { data, error } = await supabase\n  .from('${name}')\n  .select()` },
      { id: 'curl-select', code: `curl '${restUrl}/${name}?select=*&limit=10' \\\n${headers}` }
    );
  }
  if (operations.includes('insert')) {
    examples.push(
      { id: 'js-insert', code: `const { data, error } = await supabase\n  .from('${name}')\n  .insert(${jsObject(written)})` },
      { id: 'curl-insert', code: `curl -X POST '${restUrl}/${name}' \\\n${headers} \\\n  -H "Content-Type: application/json" \\\n  -H "Prefer: return=representation" \\\n  -d '${jsonBody(written)}'` }
    );
  }
  if (operations.includes('update')) {
    examples.push(
      { id: 'js-update', code: `const { data, error } = await supabase\n  .from('${name}')\n  .update(${jsObject(written)})\n  .eq('${key}', 1)` },
      { id: 'curl-update', code: `curl -X PATCH '${restUrl}/${name}?${key}=eq.1' \\\n${headers} \\\n  -H "Content-Type: application/json" \\\n  -d '${jsonBody(written)}'` }
    );
  }
  if (operations.includes('delete')) {
    examples.push(
      { id: 'js-delete', code: `const { error } = await supabase\n  .from('${name}')\n  .delete()\n  .eq('${key}', 1)` },
      { id: 'curl-delete', code: `curl -X DELETE '${restUrl}/${name}?${key}=eq.1' \\\n${headers}` }
    );
  }

  return examples;
}
