import type { IwacDoc } from '../../src/svelte/lib/types';

/** Reactive MapView props: a test changes `docs` after mounting, as App does. */
export function mapViewProps(docs: IwacDoc[]) {
  const props = $state({ docs, loading: false });
  return props;
}
