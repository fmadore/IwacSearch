import type { IwacDoc } from '../../src/svelte/lib/types';

/** ExportMenu's props, reactive: the query can change while an export is out. */
export function exportMenuProps(fetchDocs: () => Promise<{ docs: IwacDoc[]; found: number }>): {
  fetchDocs: typeof fetchDocs;
  query: string;
  found: number;
} {
  const props = $state({ fetchDocs, query: 'hadj', found: 1 });
  return props;
}
