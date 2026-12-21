<script lang="ts">
  /**
   * A FacetGroup on the English site, for tests/client/facetGroup.test.ts:
   * the translated value labels need the English i18n context.
   */
  import type { ComponentProps } from 'svelte';
  import { provideI18n } from '../../src/svelte/lib/i18nContext';
  import FacetGroup from '../../src/svelte/components/FacetGroup.svelte';

  const props: ComponentProps<typeof FacetGroup> = $props();

  provideI18n('en', 'content');
</script>

<FacetGroup {...props} />
