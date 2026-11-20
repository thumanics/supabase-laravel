// Compile-time checks of the generated `Database` typing (`npm run typecheck`; never run at runtime).
import { createClient } from '../src/index.js';

type Database = {
  public: {
    Tables: {
      notes: {
        Row: { id: number; title: string; done: boolean | null };
        Insert: { id?: number; title: string; done?: boolean | null };
        Update: { title?: string; done?: boolean | null };
      };
    };
  };
};

type Equal<A, B> = (<T>() => T extends A ? 1 : 2) extends <T>() => T extends B ? 1 : 2 ? true : false;
const assertType = <T extends true>(): T | void => undefined;

async function typed(): Promise<void> {
  const db = createClient<Database>('https://api.test');

  const list = await db.from('notes').select('*').eq('done', false);
  const rows = list.data;
  assertType<Equal<typeof rows, Database['public']['Tables']['notes']['Row'][] | null>>();

  const one = await db.from('notes').select().single();
  assertType<Equal<typeof one.data, Database['public']['Tables']['notes']['Row'] | null>>();

  const maybe = await db.from('notes').select().maybeSingle();
  assertType<Equal<typeof maybe.data, Database['public']['Tables']['notes']['Row'] | null>>();

  await db.from('notes').insert({ title: 'ok' });
  await db.from('notes').update({ done: true }).eq('id', 1);
  // @ts-expect-error `title` is required on insert
  await db.from('notes').insert({ done: true });
  // @ts-expect-error `id` is not updatable
  await db.from('notes').update({ id: 3 });

  // Untyped client and unknown tables stay usable with an explicit row type.
  const loose = createClient('https://api.test');
  const any = await loose.from<{ id: number }>('whatever').select();
  assertType<Equal<typeof any.data, { id: number }[] | null>>();
  const named = await db.from<{ n: number }>('not_generated').select();
  assertType<Equal<typeof named.data, { n: number }[] | null>>();
}

void typed;
